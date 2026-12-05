"""scripts/fetch_open_catalog.py — чистые функции: выбор фото, очистка названий и брендов, папки фото. Без сети."""
from scripts import fetch_open_catalog as foc


def test_photo_ids_front_first_then_uploads_without_repeats():
    images = {"1": {}, "2": {}, "3": {}, "front_ru": {"imgid": "3"}, "nutrition_fr": {"imgid": "2"}}
    assert foc.photo_ids(images) == ["3", "1", "2"]
    assert foc.photo_ids({str(i): {} for i in range(1, 9)}) == ["1", "2", "3", "4", "5"]
    assert foc.photo_ids({}) == []
    assert foc.photo_ids({"front_en": {"imgid": "7"}}) == []          # выбранное фото без самой загрузки — не берём


def test_name_prefers_russian_unescapes_html_and_adds_quantity():
    p = {"product_name": "Bonbons", "product_name_ru": "Конфеты &quot;Рошен&quot;", "quantity": "1 kg"}
    assert foc.product_name(p) == 'Конфеты "Рошен" 1 kg'
    assert foc.product_name({"product_name": "Pepsi 1.5", "quantity": "1.5"}) == "Pepsi 1.5"     # объём уже в названии
    assert foc.product_name({"product_name": "3913"}) == ""                                          # мусор — не название
    assert foc.product_name({"product_name_uz": "Suv", "product_name": "1"}) == "Suv"


def test_brand_first_of_list_and_junk_dropped():
    assert foc.brand_of({"brands": "Roshen, Konti"}) == "Roshen"
    assert foc.brand_of({"brands": ["Nestle"]}) == "Nestle"
    assert foc.brand_of({"brands": "3013"}) == ""


def test_image_dir_splits_long_codes():
    assert foc._image_dir("4780069000147") == "478/006/900/0147"
    assert foc._image_dir("76000010") == "76000010"


def test_rich_takes_products_with_many_photos_most_first_up_to_15():
    many = {"code": "1", "product_name": "Pepsi", "quantity": "1,5 л", "images": {str(i): {} for i in range(1, 31)}}
    few = {"code": "2", "product_name": "Fanta", "images": {"1": {}, "2": {}}}
    mid = {"code": "3", "product_name": "Sprite", "images": {str(i): {} for i in range(1, 8)}}
    assert [p["code"] for p in foc.pick_rich([few, mid, many], 6, 10)] == ["1", "3"]
    assert len(foc.photo_ids(many["images"], foc.RICH_MAX_PHOTOS)) == 15
    assert len(foc.photo_ids(many["images"])) == 5                    # обычный режим — как раньше


def test_rich_queries_and_alcohol_category():
    q = foc.rich_queries(["pepsi"], ["uzbekistan"], alcohol=True)
    assert q[0] == 'brands_tags:"pepsi" AND countries_tags:"en:uzbekistan"'
    assert any("en:beers" in x for x in q)
    assert foc.is_alcohol_tags(["en:beverages", "en:alcoholic-beverages", "en:beers"])
    assert not foc.is_alcohol_tags(["en:beers", "en:non-alcoholic-beverages"])
    assert foc.category_of({"categories_tags": ["en:beers", "en:alcoholic-beverages"]}) == "Алкоголь (21+)"


def _no_network(monkeypatch, photo_kind=""):
    monkeypatch.setattr(foc, "_photo_kind", lambda _p: photo_kind)
    monkeypatch.setattr(foc, "download", lambda _url, path: bool(path.write_bytes(b"x")) or True)
    monkeypatch.setattr(foc.time, "sleep", lambda _s: None)


def test_tobacco_is_kept_without_category_but_popular_skips_it(tmp_path, monkeypatch):
    """Табак — не запрет (владелец, 2026-11-30): обычная загрузка его берёт «Без категории» (категории «Табак (21+)» нет),
    и по названию, и по виду на фото. Загрузка самых сканируемых (--popular) отсеивает его, как раньше."""
    assert "tobacco" not in foc.RU_KINDS
    _no_network(monkeypatch, "tobacco")
    assert foc.category_of({"categories_tags": []}, tmp_path / "x.jpg") == foc.TOBACCO_CATEGORY
    p = {"code": "123", "product_name": "Red 20", "images": {"1": {}}, "_src": next(iter(foc.IMAGE_HOSTS))}
    front = {"1": {}, "front_en": {"imgid": "1", "rev": "2"}}
    row, got = foc._download_product(tmp_path, p)                                   # табак — по виду на фото
    assert got == 1 and row["category"] == "Без категории" and (tmp_path / "UZ-123" / "1.jpg").is_file()
    shop = {**p, "code": "124", "images": front}
    assert foc._download_shop(tmp_path, shop) == (None, 0) and not (tmp_path / "UZ-124").exists()
    monkeypatch.setattr(foc, "_photo_kind", lambda _p: "")
    cig = {**p, "code": "125", "product_name": "Сигареты Winston"}
    for category in (None, "", foc.TOBACCO_CATEGORY):                               # табак — по названию или по метке
        row, got = foc._download_product(tmp_path, cig, category)
        assert got == 1 and row["category"] == "Без категории" and (tmp_path / "UZ-125" / "1.jpg").is_file()
    shop = {**cig, "code": "126", "images": front}
    assert foc._download_shop(tmp_path, shop) == (None, 0) and not (tmp_path / "UZ-126").exists()
    row, got = foc._download_product(tmp_path, {**p, "code": "127", "product_name": "Pepsi 1 л"}, "Напитки")
    assert got == 1 and row["name"] == "Pepsi 1 л" and row["category"] == "Напитки"      # остальные — как раньше


def _saved_categories(out):
    with (out / "products.csv").open(encoding="utf-8-sig") as f:
        return {r["sku"]: r["category"] for r in foc.csv.DictReader(f, delimiter=";")}


def test_more_and_rich_keep_tobacco_without_the_removed_category(tmp_path, monkeypatch):
    _no_network(monkeypatch)
    src = next(iter(foc.IMAGE_HOSTS))
    cig = {"code": "12345678", "product_name": "Сигареты Winston", "quantity": "20", "images": {"1": {}}, "_src": src}
    pepsi = {"code": "12345679", "product_name": "Pepsi", "quantity": "1 л", "images": {"1": {}}, "_src": src}
    monkeypatch.setattr(foc, "search_off", lambda *_a, **_k: [cig, pepsi])
    monkeypatch.setattr(foc, "search_other", lambda *_a: [])
    expected = {"UZ-12345678": "Без категории", "UZ-12345679": "Напитки"}
    foc.fetch_more(tmp_path / "more", ["uzbekistan"], 10, 10, set())
    assert _saved_categories(tmp_path / "more") == expected
    foc.fetch_rich(tmp_path / "rich", ["winston"], ["uzbekistan"], 1, 10, False, set())
    assert _saved_categories(tmp_path / "rich") == expected


def test_enrich_does_not_bring_the_tobacco_category_back():
    from scripts import enrich_open_catalog as enrich
    assert enrich.category_for({}, "Сигареты Winston") == "" and enrich.category_for({}, "Pepsi 1 л") == "Напитки"


def test_shop_photos_front_crop_first_without_ingredients_and_nutrition():
    images = {"1": {}, "2": {}, "3": {}, "4": {}, "front_ru": {"imgid": "3", "rev": "12"},
              "ingredients_ru": {"imgid": "2"}, "nutrition_ru": {"imgid": "4"}}
    assert foc.shop_photos(images) == [("front_ru.jpg", "front_ru.12"), ("1.jpg", "1"), ("3.jpg", "3")]
    assert foc.shop_photos({"1": {}, "2": {}}) == []                  # нет лицевой стороны — товар не берём
    many = {**{str(i): {} for i in range(1, 30)}, "front_en": {"imgid": "1", "rev": "5"}}
    assert len(foc.shop_photos(many)) == foc.POPULAR_MAX_PHOTOS


def test_popular_skips_alcohol_tobacco_and_products_without_front():
    front = {"1": {}, "front_en": {"imgid": "1", "rev": "2"}}
    ok = {"code": "1", "product_name": "Pepsi", "images": front}
    beer = {"code": "2", "product_name": "Baltika", "images": front, "categories_tags": ["en:beers", "en:alcoholic-beverages"]}
    cig = {"code": "3", "product_name": "Winston", "images": front, "categories_tags": ["en:tobacco"]}
    nofront = {"code": "4", "product_name": "Fanta", "images": {"1": {}}}
    assert [p["code"] for p in foc.pick_popular([ok, beer, cig, nofront], 10)] == ["1"]


def test_topup_takes_fronts_first_without_text_photos_and_without_already_downloaded():
    images = {"1": {}, "2": {}, "3": {}, "front_ru": {"imgid": "3", "rev": "7"}, "front_en": {"imgid": "1"},
              "ingredients_ru": {"imgid": "2"}}
    # лицевые вперёд (ru раньше en), снимок состава (2) не берём, уже скачанное — мимо
    assert foc.topup_photos(images, set()) == [("front_ru.jpg", "front_ru.7"), ("front_en.jpg", "1"),
                                               ("1.jpg", "1"), ("3.jpg", "3")]
    assert foc.topup_photos(images, {"front_ru.jpg", "1.jpg"}) == [("front_en.jpg", "1"), ("3.jpg", "3")]
    assert foc.topup_photos(images, set(), limit=2) == [("front_ru.jpg", "front_ru.7"), ("front_en.jpg", "1")]
    assert foc.topup_photos({}, set()) == []
    # всё, что есть в открытой базе, уже скачано — доснимать нечего
    assert foc.topup_photos({"1": {}, "front_ru": {"imgid": "1"}}, {"1.jpg", "front_ru.jpg"}) == []


def test_topup_other_language_front_is_taken_last():
    images = {"front_kk": {"imgid": "1"}, "front_ru": {"imgid": "2"}, "1": {}}
    assert [f for f, _ in foc.topup_photos(images, set())] == ["front_ru.jpg", "front_kk.jpg", "1.jpg"]
