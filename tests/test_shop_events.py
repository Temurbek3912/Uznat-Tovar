"""Действия покупателей и рекомендации (задание владельца 2026-11-27): журнал обезличен (без адреса, устройства, фото), хранится
90 дней; «похожие товары» — по виду из индекса и по категории; «с этим смотрят» — когда данных хватает; сводка и советы владельцу."""
from __future__ import annotations

import json
from datetime import timedelta

import numpy as np
import pytest

pytest.importorskip("fastapi")

from app.core.security import utcnow  # noqa: E402
from app.db.models import PRODUCT_ARCHIVED, Product, ShopEventORM  # noqa: E402
from app.services import shop_events, shop_recs  # noqa: E402
from tests.test_public_api import barcode_jpeg, env, identify  # noqa: E402,F401 — общая подделка сервера покупателя

VISIT = "abcdefgh12345678"


def event(e, kind, **extra):
    return e.client.post("/api/v1/public/event", json={"kind": kind, "lang": "uz", "visit": VISIT, **extra})


def rows(e):
    with e.Session() as db:
        return db.query(ShopEventORM).order_by(ShopEventORM.at).all()


def test_events_are_anonymous_checked_and_search_counts_are_the_servers(env):
    env.routes.browse_limit.reset()
    for kind, extra in (("open", {}), ("list", {}), ("card", {"ref": env.cola}), ("search", {"query": "  КОЛА "}),
                        ("search", {"query": "айран"}), ("search", {"query": "4780001234562"}),
                        ("rec", {"ref": env.fanta, "source": "together"}), ("rec", {"ref": env.fanta, "source": "hack"}),
                        ("search", {"query": "+998 90 123-45-67"}), ("search", {"query": "998901234567"}),
                        ("search", {"query": "Ali@mail.uz"}),         # телефон и почта в журнал не попадают
                        ("photo", {}), ("hack", {}), ("card", {"ref": "ghost"}), ("search", {"query": "   "})):
        assert event(env, kind, **extra).status_code == 204          # всегда 204: журнал покупателю не мешает
    got = [(r.kind, r.query, r.found, r.source, r.product_id) for r in rows(env)]
    assert got == [("open", None, None, None, None), ("list", None, None, None, None), ("card", None, None, None, env.cola),
                   ("search", "кола", 1, None, None), ("search", "айран", 0, None, None),
                   ("barcode", "4780001234562", 1, "typed", None),   # набранный штрихкод — «штрихкод», нашёлся товар
                   ("rec", None, None, "together", env.fanta), ("rec", None, None, None, env.fanta)]
    assert {(r.lang, r.visit) for r in rows(env)} == {("uz", VISIT)}
    columns = set(ShopEventORM.__table__.columns.keys())
    assert columns == {"id", "at", "kind", "lang", "visit", "product_id", "query", "found", "source"}     # ни адреса, ни устройства
    assert event(env, "open", visit="<script>", lang="xx").status_code == 204
    assert (rows(env)[-1].visit, rows(env)[-1].lang) == (None, None)


def test_identify_records_a_photo_or_barcode_event_with_the_visit(env):
    env.client.post(f"/api/v1/public/identify?lang=en&visit={VISIT}", content=barcode_jpeg(), headers={"Content-Type": "image/jpeg"})
    env.answer = {"status": "unknown", "product": None, "candidates": [], "demo_mode": False}
    identify(env)
    got = [(r.kind, r.source, r.product_id, r.found, r.lang, r.visit) for r in rows(env)]
    assert got == [("barcode", "photo", env.cola, 1, "en", VISIT), ("photo", None, None, 0, None, None)]


def test_typed_searches_count_once_and_old_rows_go_away():
    class R:
        def __init__(self, visit, query):
            self.visit, self.query = visit, query
    seq = [R("a", "мол"), R("a", "моло"), R("b", "мо"), R("a", "молоко"), R("a", "хлеб"), R(None, "x"), R(None, "xy")]
    assert [(r.visit, r.query) for r in shop_events.last_searches(seq)] == [("b", "мо"), ("a", "молоко"), ("a", "хлеб"),
                                                                           (None, "x"), (None, "xy")]
    assert shop_events.make_row("search", query="Ё" * 300).query == "е" * shop_events.QUERY_MAX
    assert shop_events.make_row("barcode", query="12ab").query is None


def test_old_events_are_purged(env):
    with env.Session() as db:
        db.add(ShopEventORM(at=utcnow() - timedelta(days=shop_events.KEEP_DAYS + 1), kind="open"))
        db.add(ShopEventORM(at=utcnow(), kind="open"))
        db.commit()
        assert shop_events.purge_old(db) == 1


def _views(db, visits):
    now = utcnow()
    for visit, ids in visits.items():
        for pid in ids:
            db.add(ShopEventORM(at=now, kind="card", visit=visit, product_id=pid))
    db.commit()


def test_related_similar_by_look_then_category_and_together_only_with_enough_data(env, tmp_path, monkeypatch):
    from app.pipeline.matcher import NumpyCatalogIndex

    env.routes.browse_limit.reset()
    with env.Session() as db:
        water = Product(sku="WATER", name="Вода", brand="", category="Вода")
        chips = Product(sku="CHIPS", name="Чипсы", brand="", category="Снеки")
        old = Product(sku="OLD", name="Старая кола", brand="", category="Напитки", status=PRODUCT_ARCHIVED)
        db.add_all([water, chips, old])
        db.commit()
        ids = {p.sku: p.id for p in db.query(Product)}
    index = NumpyCatalogIndex()
    vec = lambda *x: np.array(x, np.float32) / np.linalg.norm(x)  # noqa: E731
    index.add(ids["COLA"], np.stack([vec(1, 0, 0), vec(1, .1, 0)]))
    index.add(ids["WATER"], vec(.9, .2, 0))          # по виду похожа на колу, хотя категория другая
    index.add(ids["OLD"], vec(1, 0, 0))              # в архиве — не советуется
    index.add(ids["CHIPS"], vec(0, 0, 1))            # не похож
    path = tmp_path / "catalog.npz"
    index.save(str(path))
    monkeypatch.setattr(shop_recs, "_index_path", lambda: path)

    body = env.client.get(f"/api/v1/public/related/{ids['COLA']}").json()
    assert [i["name"] for i in body["similar"]] == ["Вода", "Фанта 0,5 л"]        # по виду, затем той же категории
    assert body["together"] == [] and set(body["similar"][0]) >= {"ref", "has_photo", "name"}
    with env.Session() as db:
        _views(db, {"v1": [ids["COLA"], ids["CHIPS"]]})
    assert env.client.get(f"/api/v1/public/related/{ids['COLA']}").json()["together"] == []       # одна вкладка — мало
    with env.Session() as db:
        _views(db, {"v2": [ids["CHIPS"], ids["COLA"]], "v3": [ids["OLD"], ids["COLA"]], "v4": [ids["OLD"], ids["COLA"]]})
    body = env.client.get(f"/api/v1/public/related/{ids['COLA']}").json()
    assert [i["name"] for i in body["together"]] == ["Чипсы"]                      # товар в архиве не советуется
    assert "Чипсы" not in [i["name"] for i in body["similar"]]
    assert env.client.get(f"/api/v1/public/related/{ids['OLD']}").status_code == 404
    assert env.client.get("/api/v1/public/related/ghost").json()["code"] == "public_product_not_found"

    monkeypatch.setattr(shop_recs, "_index_path", lambda: tmp_path / "none.faiss")     # нет индекса — только категория
    assert [i["name"] for i in env.client.get(f"/api/v1/public/related/{ids['COLA']}").json()["similar"]] == ["Фанта 0,5 л"]


def test_similar_skips_withdrawn_photos_and_weak_matches_of_another_category(env, tmp_path):
    from app.pipeline.matcher import NumpyCatalogIndex

    path = tmp_path / "catalog.npz"
    index = NumpyCatalogIndex()
    with env.Session() as db:
        milk = Product(sku="MILK", name="Молоко", brand="", category="Молочное")
        db.add(milk)
        db.commit()
        index.add(env.cola, np.array([[1, 0]], np.float32), ["good"])
        index.add(env.cola, np.array([[0, 1]], np.float32), ["bad"])
        index.add(milk.id, np.array([[.6, .8]], np.float32))            # похож на 0,6 — для другой категории мало
        index.add(env.fanta, np.array([[.55, .835]], np.float32))       # той же категории и похож меньше — советуется
        index.save(str(path))
        ids, matrix = shop_recs.centroids(path, frozenset({(env.cola, "bad")}))
        assert matrix[ids.index(env.cola)].tolist() == [1, 0]
        assert shop_recs.centroids(path)[1][ids.index(env.cola)].tolist() != [1, 0]      # список фото сменился — пересчитано
        import unittest.mock as mock
        with mock.patch("app.services.product_images.PhotoRegistry.excluded_sources", lambda self: {(env.cola, "bad")}):
            assert shop_recs.similar(db, db.get(Product, env.cola), path=path) == [env.fanta]


def test_unreadable_index_falls_back_to_the_category_and_is_tried_again_later(env, tmp_path, monkeypatch):
    path = tmp_path / "catalog.faiss"
    path.write_bytes(b"broken")
    with env.Session() as db:
        assert shop_recs.similar(db, db.get(Product, env.cola), path=path) == [env.fanta]
    calls = []
    monkeypatch.setattr(shop_recs, "_load_centroids", lambda p, x: calls.append(1) or (["a"], np.ones((1, 1))))
    import time
    assert shop_recs.centroids(path) == ([], None) and not calls          # сразу не повторяется
    assert shop_recs.centroids(path, clock=lambda: time.monotonic() + shop_recs.RETRY_SECONDS + 1)[0] == ["a"]


def test_model_gets_the_scan_summary_whole_when_there_is_a_lot_of_data(env):
    from app.db.models import ScanEventORM
    from app.services import assistant, assistant_tools as T

    with env.Session() as db:
        for n in range(8):
            db.add(ScanEventORM(at=utcnow(), status="not_in_catalog", guess_name=f"{n} длинное название товара " + "ы" * 40))
            db.add(ShopEventORM(at=utcnow(), kind="search", query=f"{n} " + "щ" * 55, found=0, lang="ru", visit=f"visit{n:04d}"))
        db.commit()
        out = T.scan_problems(db, {})
        assert len(out["missing"]) == 8 and len(json.dumps(out, ensure_ascii=False)) < assistant.MAX_RESULT_CHARS


def test_owner_summary_and_hints_say_what_to_add_and_what_needs_a_photo_or_price(env):
    from app.services import assistant, assistant_tools as T

    now = utcnow()
    with env.Session() as db:
        assert T.shopper_report(db, 30)["started"] is False
        for n, (visit, lang) in enumerate((("v1", "ru"), ("v2", "uz"), ("v3", "uz"))):
            db.add(ShopEventORM(at=now - timedelta(minutes=10 - n), kind="open", visit=visit, lang=lang))
            db.add(ShopEventORM(at=now - timedelta(minutes=9 - n), kind="card", visit=visit, product_id=env.fanta))
        for q, found in (("айр", 0), ("айран", 0), ("кола", 1)):
            db.add(ShopEventORM(at=now, kind="search", visit="v1", query=q, found=found))
            now += timedelta(seconds=1)
        db.add(ShopEventORM(at=now - timedelta(days=40), kind="search", visit="v9", query="старое", found=0))
        db.commit()
        rep = T.shopper_report(db, 30)
        assert (rep["visits"], rep["langs"], rep["searches"]) == (3, {"ru": 1, "uz": 2}, 2)
        assert rep["not_found"] == [{"query": "айран", "times": 1}]
        assert rep["viewed"] == [{"sku": "FANTA", "name": "Фанта 0,5 л", "views": 3}]
        assert rep["needs"] == [{"sku": "FANTA", "name": "Фанта 0,5 л", "views": 3, "tips": ["no_photo", "no_price"]}]
        hints = {h["code"]: h for h in T.hints(db)["hints"]}
        assert hints["searched_missing"]["names"] == ["айран"] and hints["viewed_needs"]["n"] == 1
        out = T.scan_problems(db, {})
        assert out["shoppers"]["not_found"] == [{"query": "айран", "times": 1}]
        assert "добавьте фото" in out["shoppers"]["needs"][0]["advice"]
        assert len(json.dumps(out, ensure_ascii=False)) < assistant.MAX_RESULT_CHARS


SHOPPER_QUESTIONS = {
    "ru": "Что ищут покупатели и чего нет в каталоге?", "uz": "Xaridorlar nima qidiradi va katalogda nima yoʻq?",
    "uz-Cyrl": "Харидорлар нима қидиряпти ва каталогда нима йўқ?",
    "en": "What do shoppers look for that is not in the catalog?",
}
SHOPPER_TITLES = {      # что искали / искали, а нет / сканировали, а нет — три разных списка
    "ru": ("Что ищут чаще всего", "Искали, а в каталоге нет: 1", "Сканировали, а в каталоге нет: 1"),
    "uz": ("Eng koʻp nima qidirishadi", "Qidirishgan, katalogda yoʻq: 1", "Skanerlashdi, lekin katalogda yoʻq: 1"),
    "uz-Cyrl": ("Энг кўп нима қидиришади", "Қидиришган, каталогда йўқ: 1", "Сканерлашди, лекин каталогда йўқ: 1"),
    "en": ("Most searched", "Searched for, not in the catalog: 1", "Scanned but not in the catalog: 1"),
}


@pytest.mark.parametrize("lang", list(SHOPPER_QUESTIONS))
def test_what_shoppers_look_for_is_answered_by_the_program_in_the_owners_language(env, lang):
    """Живая модель (2026-11-29) теряла поиск, называла сканы поиском и по-узбекски отвечала по-русски."""
    from types import SimpleNamespace

    from app.core.security import CurrentUser, Role
    from app.db.models import ScanEventORM
    from app.services import assistant

    def model(*_a, **_k):
        raise AssertionError("модель не нужна")

    settings = SimpleNamespace(naming_enabled=True, assistant_enabled=True, naming_vision_url="http://127.0.0.1:1/v1",
                               naming_vision_model="m")
    now = utcnow()
    with env.Session() as db:
        db.add(ShopEventORM(at=now, kind="open", visit="v1"))
        for n, (visit, query, found) in enumerate((("v1", "qatiq {x}", 0), ("v2", "qatiq {x}", 0), ("v3", "coca", 7))):
            db.add(ShopEventORM(at=now + timedelta(seconds=n), kind="search", visit=visit, query=query, found=found))
        db.add(ScanEventORM(at=now, status="not_in_catalog", guess_name="computer mouse"))
        db.commit()
        reply = assistant.chat(db, CurrentUser(id="u1", username="o", role=Role.ADMIN),
                               [{"role": "user", "content": SHOPPER_QUESTIONS[lang]}], lang, settings, http_post=model)
    assert reply.tools == [{"name": "scan_problems", "ok": True}] and reply.proposal is None
    parts = {block.split("\n")[0].rstrip(":"): block for block in reply.text.split("\n\n")
             if block.split("\n")[0].rstrip(":") in SHOPPER_TITLES[lang]}
    searched, not_found, scanned = (parts[title] for title in SHOPPER_TITLES[lang])
    assert "coca" in searched and "7" in searched and "qatiq {x}" in searched
    assert "qatiq {x}" in not_found and "2" in not_found and "coca" not in not_found and "computer mouse" not in not_found
    assert "computer mouse" in scanned and "qatiq" not in scanned


def test_only_the_question_about_shopper_searches_is_answered_by_the_program():
    from app.services.assistant import shoppers_days

    for said, days in (("Что искали клиенты за неделю?", 7), ("Чего ищут покупатели за 2 недели", 14),
                       ("Какие товары искали покупатели за 10 дней?", 10), ("Mijozlar nimani qidiryapti?", 30),
                       ("What are customers searching for?", 30), *((q, 30) for q in SHOPPER_QUESTIONS.values())):
        assert shoppers_days(said) == days, said
    for said in ("Покупатели ищут молоко, оно есть?", "Какие товары без фото?", "Что ты умеешь искать?",
                 "Какие товары плохо узнаются и что с ними сделать?", "Покупатели ищут Фанту, поставь цену 9000",
                 "Xaridorlar sut soʻrayapti, bormi?", "What do customers scan?"):
        assert shoppers_days(said) is None, said
