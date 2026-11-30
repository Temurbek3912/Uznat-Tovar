"""Группы категорий (этап 2 плана docs/IMPROVEMENT_PLAN_2026-11-28.md): 8 групп сверху, внутри — 25 категорий."""
from __future__ import annotations

import json
import re
from datetime import datetime
from pathlib import Path

import pytest

pytest.importorskip("sqlalchemy")

from sqlalchemy import create_engine  # noqa: E402
from sqlalchemy.orm import sessionmaker  # noqa: E402
from sqlalchemy.pool import StaticPool  # noqa: E402

from app.core.security import CurrentUser, Role  # noqa: E402
from app.db import migrate  # noqa: E402
from app.db.models import PRODUCT_ARCHIVED, AuditEvent, CategoryGroupORM, Product, ProductBarcodeORM  # noqa: E402
from app.services import assistant as A  # noqa: E402
from app.services import assistant_tools as T  # noqa: E402
from app.services import categories as cats  # noqa: E402
from app.services import category_groups as CG  # noqa: E402
from app.services import group_words as G  # noqa: E402
from tests.test_assistant import OWNER, SETTINGS, FakeModel  # noqa: E402

ROOT = Path(__file__).resolve().parents[1]
FRONT = ROOT / "frontend"

# Состав, согласованный владельцем 28.11.2026; «Табак (21+)» он убрал 30.11.2026. Записан здесь ещё раз, а не взят из программы.
AGREED = {
    "food": ["Молочные продукты", "Бакалея", "Соусы и специи", "Заморозка", "Консервы", "Хлеб и выпечка", "Мясо и рыба",
             "Овощи и фрукты"],
    "drinks": ["Напитки", "Чай и кофе"],
    "sweets": ["Сладости", "Снеки"],
    "kids": ["Детские товары", "Игрушки"],
    "beauty": ["Косметика и гигиена", "Лекарства"],
    "household": ["Бытовая химия", "Товары для дома", "Товары для животных"],
    "fashion": ["Одежда", "Обувь", "Сумки", "Аксессуары"],
    "other": ["Электроника", "Канцтовары"],
}


# --- состав и переводы -----------------------------------------------------------------------------------------------------------

def test_groups_are_the_ones_the_owner_agreed_to():
    assert {g.code: [cats.RU_BY_KIND[k] for k in g.kinds] for g in cats.GROUPS} == AGREED
    assert [g.code for g in cats.GROUPS] == list(AGREED), "порядок групп"
    inside = [k for g in cats.GROUPS for k in g.kinds]
    assert sorted(inside) == sorted(c.kind for c in cats.CATEGORIES) and len(inside) == 25, "каждая категория — ровно в одной группе"


def test_agreed_document_has_the_same_groups():
    text = (ROOT / "docs" / "CATEGORY_GROUPS_2026-11-28.md").read_text(encoding="utf-8")
    rows = re.findall(r"^\| \d\. ([^|]+?) \| ([^|]+?) \|", text, re.M)
    in_doc = {name: re.findall(r"(?:^|, )(.+?) \(\d+\)", inside) for name, inside in rows}
    assert in_doc == {cats.GROUP_BY_CODE[code].ru: names for code, names in AGREED.items()}


def test_page_list_matches_the_program():
    text = (FRONT / "catalog.js").read_text(encoding="utf-8")
    table = json.loads(re.search(r"var CATEGORY_GROUPS = (\{.*?\});", text).group(1))
    assert table == AGREED and list(table) == list(AGREED)


@pytest.mark.parametrize("lang,attr", [("ru", "ru"), ("uz", "uz"), ("uz-cyrl", "uz_cyrl"), ("en", "en")])
def test_page_group_names_match_the_program(lang, attr):
    text = (FRONT / f"i18n.{lang}.js").read_text(encoding="utf-8")
    assert dict(re.findall(r'"group_name\.([a-z_]+)": "([^"]*)"', text)) == {g.code: getattr(g, attr) for g in cats.GROUPS}
    label = {"uz-cyrl": "uz-Cyrl"}.get(lang, lang)
    assert [cats.group_label(g.code, label) for g in cats.GROUPS] == [getattr(g, attr) for g in cats.GROUPS]


def test_owner_screens_say_category_and_not_kind():
    """«Вид товара» с экранов убран; «узнаётся по виду» — про внешний вид, остаётся."""
    for lang, word in (("ru", r"[Вв]ид(?:ы)? товар"), ("uz", r"[Mm]ahsulot turi"), ("uz-cyrl", r"[Мм]аҳсулот тури")):
        text = (FRONT / f"i18n.{lang}.js").read_text(encoding="utf-8")
        assert not re.search(word, text), lang


def test_own_category_is_in_other_or_in_the_chosen_group():
    assert cats.group_of("Бакалея") == "food" and cats.group_of(" Игрушки ") == "kids"
    assert cats.group_of("Моя полка") == "other" and cats.group_of("Моя полка", {"Моя полка": "food"}) == "food"
    assert cats.group_of("Моя полка", {"Моя полка": "нет такой"}) == "other"
    assert cats.group_of("Бакалея", {"Бакалея": "drinks"}) == "food", "категория программы из своей группы не уходит"
    assert cats.group_of("Без категории") == cats.group_of("") == cats.group_of(None) == ""


# --- разбор слов -----------------------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("said,codes", [
    ("Сколько у нас продуктов питания?", ("food",)),
    ("Озиқ-овқат маҳсулотлари нечта?", ("food",)),
    ("Сколько товаров в группе «Одежда, обувь, сумки»?", ("fashion",)),
    ("Сколько товаров в группе Напитки?", ("drinks",)),
    ("Ichimliklar guruhida nechta mahsulot bor?", ("drinks",)),
    ("Ичимликлар гуруҳида нечта маҳсулот бор?", ("drinks",)),
    ("Goʻzallik va salomatlik guruhida nechta?", ("beauty",)),
    ("How many products are in the Drinks group?", ("drinks",)),
    ("Сколько у нас сладостей и снеков?", ("sweets",)),
    ("Сколько товаров в группах Напитки и Детское?", ("drinks", "kids")),
    ("Сколько товаров в категории Продукты?", ("food",)),
    # не группа
    ("Сколько напитков?", ()), ("Сколько товаров в категории Напитки?", ()), ("Сколько сладостей?", ()),
    ("Сколько всего продуктов?", ()), ("Сколько детских товаров?", ()), ("Сколько товаров для дома?", ()),
    ("Сколько молочных продуктов?", ()), ("Сколько еды для кошек?", ()), ("How many cat food products?", ()),
    ("Какие у нас группы?", ()), ("", ()), (None, ()),
])
def test_group_names_in_the_owners_words(said, codes):
    assert G.named(said).codes == codes


def test_the_rest_of_the_words_and_the_marker():
    found = G.named("Сколько молочных в группе Продукты?")
    assert found.marker and "molochnyh" in found.rest and "produkty" not in found.rest
    assert not G.named("Сколько продуктов питания?").marker
    assert G.named("Сколько напитков?").rest == "Сколько напитков?", "групп нет — текст как был"


def test_brand_and_own_category_names_are_not_groups():
    assert G.named("Подними цены на все товары бренда Food Master", ["Food Master"]).codes == ()
    assert G.named("Сколько товаров Food Master в группе Напитки?", ["Food Master"]).codes == ("drinks",)
    own = G.own_names("Сколько товаров в категории Продукты?", ["Food"], ["Продукты", "Еда для кошек"])
    assert own == ["Продукты", "Еда для кошек"], "бренд Food сам называется как группа — уступает ей"
    assert G.own_names("Сколько товаров в группе Продукты?", [], ["Продукты"]) == []
    assert G.only_group("продукты питания") == ("food",) and G.only_group("Food Master") == ()
    assert G.only_group("Еда", ["Еда"]) == () and G.only_group("напитки") == ()


# --- счёт и ответы помощника -----------------------------------------------------------------------------------------------------

@pytest.fixture(name="Shop")
def _shop(tmp_path):
    engine = create_engine(f"sqlite:///{tmp_path / 'shop.sqlite'}", connect_args={"check_same_thread": False})
    migrate.upgrade_to_head(engine)
    S = sessionmaker(bind=engine, autoflush=False, autocommit=False)
    rows = [
        ("F1", "Кефир 1 л", "Nestle", "Молочные продукты", 12000), ("F2", "Гречка 1 кг", "Food Master", "Бакалея", None),
        ("F3", "Рис 1 кг", "Food Master", "Бакалея", 15000), ("D1", "Pepsi 1 л", "Pepsi", "Напитки", 9000),
        ("D2", "Фанта 1 л", "Fanta", "Напитки", None), ("T1", "Чай Lipton 25 пак.", "Lipton", "Чай и кофе", 18000),
        ("S1", "Snickers 50 г", "Mars", "Сладости", 7000), ("S2", "Чипсы Lays", "Lays", "Снеки", 8000),
        ("K1", "Подгузники", "Не указан", "Детские товары", 90000), ("O1", "Открытка", "Не указан", "Моя полка", 3000),
        ("N1", "Непонятно что", "Не указан", "Без категории", None),
    ]
    with S() as db:
        for n, (sku, name, brand, cat, price) in enumerate(rows):
            p = Product(sku=sku, name=name, brand=brand, category=cat, expected_price=price, created_at=datetime(2026, 11, 1, 0, n))
            db.add(p)
            db.flush()
            if sku[0] in "FD":
                db.add(ProductBarcodeORM(barcode=f"47800000{n:05d}", product_id=p.id))
        db.add(Product(sku="OLD", name="Старый сок", brand="Не указан", category="Напитки", status=PRODUCT_ARCHIVED))
        db.commit()
    yield S
    engine.dispose()


def _talk(Shop, said, lang="ru", model=None):
    with Shop() as db:
        return A.chat(db, OWNER, [{"role": "user", "content": said}], lang, SETTINGS, http_post=model or FakeModel())


def test_counts_of_groups_and_missing_things(Shop):
    with Shop() as db:
        food = T.count_products(db, {"group": "food"})
        assert food["total"] == 3 and food["summary"] == "Товаров в группе «Продукты»: 3 (Бакалея — 2, Молочные продукты — 1)."
        assert T.count_products(db, {"group": "food", "without": "price"})["total"] == 1
        assert T.count_products(db, {"group": "food", "price_to": 12000})["total"] == 1
        assert T.count_products(db, {"group": "drinks", "without": "barcode"})["total"] == 1
        assert T.count_products(db, {"group": "fashion"})["total"] == 0
        assert T.count_products(db, {"group": "other"})["total"] == 1, "своя категория — в «Прочем», «Без категории» — нет"
        drinks = T.count_products(db, {"category": "Напитки", "also": "drinks", "without": "price"})
        assert drinks["total"] == 1 and drinks["also_total"] == 1, "«без цены» действует и на число всей группы"
        assert "also_total" not in T.count_products(db, {"category": "Детские товары", "also": "kids"}), "в группе она одна"
        both = T.count_products(db, {"group": "food", "category": "Напитки"})
        assert both["total"] == 5 and both["summary"].startswith("Товаров в группе «Продукты» и в категории «Напитки»: 5 (")
        missing = T.products_missing(db, {"field": "price", "group": "food"})
        assert missing["total"] == 1 and [i["sku"] for i in missing["items"]] == ["F2"]
        assert T.products_missing(db, {"field": "price", "group": "food", "category": "Напитки"})["total"] == 2
        assert "groups" not in T.catalog_overview(db, {}), "в сводке для модели групп нет: с ними она выдумывала категории"
        overview = T.group_counts(db, db.query(Product).filter(Product.status == "active").all())
        assert overview == {"Продукты": 3, "Напитки": 3, "Сладости и снеки": 2, "Детское": 1, "Красота и здоровье": 0,
                            "Для дома": 0, "Одежда, обувь, сумки": 0, "Прочее": 1}
        assert sum(overview.values()) == 10, "и ещё один товар без категории"


def test_own_category_is_counted_in_the_chosen_group(Shop):
    with Shop() as db:
        assert CG.set_group(db, " Моя полка ", "kids") == ("other", "kids")
        db.commit()
        assert CG.own_groups(db) == {"Моя полка": "kids"} and CG.set_group(db, "Моя полка", "food") == ("kids", "food")
        db.commit()
        assert T.count_products(db, {"group": "food"})["total"] == 4 and T.count_products(db, {"group": "other"})["total"] == 0
        db.get(CategoryGroupORM, "Моя полка").group_code = "старый код"
        db.commit()
        assert CG.own_groups(db) == {}, "неизвестный код из базы — как будто группа не выбрана"
        for name, group, code in (("Моя полка", "nope", "category_group_unknown"), ("Бакалея", "other", "category_group_fixed"),
                                  ("Без категории", "other", "category_group_fixed"), ("", "other", "category_group_fixed"),
                                  ("Такой нет", "other", "category_not_found")):
            with pytest.raises(CG.CategoryGroupError) as err:
                CG.set_group(db, name, group)
            assert err.value.code == code


def test_count_arguments(Shop):
    with Shop() as db:
        for said, expected in (
                ("Сколько продуктов питания без цены?", {"group": "food", "without": "price"}),
                ("Сколько напитков?", {"category": "Напитки", "also": "drinks"}),
                ("Сколько товаров в категории Напитки?", {"category": "Напитки"}),
                ("Сколько молочных продуктов питания?", {"category": "Молочные продукты"}),
                ("Сколько у нас еды и напитков?", {"group": "food", "category": "Напитки"}),
                ("Сколько товаров в группах Напитки и Детское?", {"group": "drinks,kids"}),
                ("Сколько товаров Food Master?", {"brand": "Food Master"}),
                ("Сколько всего продуктов?", {"also": "food"}), ("Сколько всего товаров?", {}),
                ("Сколько еды для кошек?", None), ("How much does Pepsi cost?", None)):
            assert A.count_args(db, said) == expected, said
        assert A.missing_args(db, "Какие продукты питания без цены?") == {"field": "price", "group": "food"}
        assert not A.asks_count("How much is Pepsi?") and A.asks_count("How much food do we have?")


def test_model_cannot_choose_the_group_for_missing_products(Shop):
    def args(said, given):
        with Shop() as db:
            return A.missing_in_category(db, "products_missing", {"field": "price", **given}, [{"role": "user", "content": said}])
    assert args("Что без цены?", {"group": "food"}) == {"field": "price"}
    assert args("Что из продуктов питания без цены?", {"category": "Бакалея"}) == {"field": "price", "group": "food"}
    assert args("Какая еда для кошек без цены?", {}) == {"field": "price"}


def test_group_answer_comes_from_the_program_without_the_model(Shop):
    model = FakeModel()
    reply = _talk(Shop, "Сколько напитков?", model=model)
    assert reply.text == "Товаров в категории «Напитки»: 2. Во всей группе «Напитки» (категории: Напитки, Чай и кофе): 3."
    assert _talk(Shop, "Сколько товаров в группе Напитки?", model=model).text == \
        "Товаров в группе «Напитки»: 3 (Напитки — 2, Чай и кофе — 1)."
    assert _talk(Shop, "Ichimliklar guruhida nechta mahsulot bor?", "uz", model).text == \
        "«Ichimliklar» guruhidagi mahsulotlar: 3 ta (Ichimliklar — 2, Choy va qahva — 1)."
    assert _talk(Shop, "Сколько всего продуктов в каталоге?", model=model).text.startswith("Товаров в каталоге: 11, в архиве: 1.")
    groups = _talk(Shop, "Какие у нас группы?", model=model).text
    assert groups.startswith("Групп: 8. Продукты — 3; Напитки — 3;") and groups.endswith("Без категории: 1.")
    assert _talk(Shop, "Nechta guruh bor?", "uz", model).text.startswith("Guruhlar: 8 ta.")
    assert model.calls == []


def test_find_products_answers_about_a_group(Shop):
    with Shop() as db:
        found = T.find_products(db, {"query": "продукты питания"})
        assert found["total"] == 3 and found["category"] == "Бакалея, Молочные продукты" and "группа «Продукты»" in found["summary"]
        assert {i["sku"] for i in T.find_products(db, {"query": "Food Master"})["items"]} == {"F2", "F3"}
        assert "category_total" not in T.find_products(db, {"query": "Food Master"})
        assert T.find_products(db, {"query": "одежда обувь сумки"})["total"] == 0


# --- просьбы изменить ------------------------------------------------------------------------------------------------------------

@pytest.mark.parametrize("said,lang", [
    ("Подними цены на всю группу Напитки на 5%", "ru"), ("Убери в архив все продукты питания", "ru"),
    ("Убери в архив группу Напитки", "ru"), ("Barcha oziq-ovqat mahsulotlari narxini 10% ga oshiring", "uz"),
    ("Ичимликлар гуруҳини архивга олинг", "uz-Cyrl"), ("Archive all food products", "en"),
])
def test_a_whole_group_is_not_changed(Shop, said, lang):
    model = FakeModel()
    reply = _talk(Shop, said, lang, model)
    assert reply.proposal is None and model.calls == []
    start = {"ru": "это группа", "uz": "bu guruh", "uz-Cyrl": "бу гуруҳ", "en": "is a group"}[lang]
    assert start in reply.text


def _bulk(query, where="category"):
    return {"tool": "propose_bulk", "args": {"where": where, "query": query, "change": "price_percent", "value": 5}}


def test_group_word_without_all_does_not_become_groceries(Shop):
    """«Oziq-ovqat» по словарю категорий — «Бакалея»: без «все» карточка выходила только на неё (проверка 2026-11-29)."""
    for query in ("oziq-ovqat", "Озиқ-овқат"):
        reply = _talk(Shop, "Oziq-ovqat narxini 5% ga oshiring", "uz", FakeModel(_bulk(query), {"tool": "", "text": "?"},
                                                                                {"tool": "", "text": "?"}))
        assert reply.proposal is None and "группа категорий" in (reply.proposal_error or ""), query


def test_all_drinks_are_only_the_drinks_category(Shop):
    """В каталоге есть и «Напитки», и «Чай и кофе»: «все напитки» чай и кофе не захватывают."""
    for said, lang in (("Подними цены на все напитки на 5%", "ru"), ("Barcha ichimliklar narxini 5% ga oshiring", "uz"),
                       ("Raise prices of all drinks by 5%", "en")):
        reply = _talk(Shop, said, lang, FakeModel(_bulk("Напитки")))
        assert reply.proposal["categories"] == ["Напитки"] and "T1" not in json.dumps(reply.proposal), said
    reply = _talk(Shop, "Убери в архив все напитки")
    assert reply.proposal["categories"] == ["Напитки"]


def test_brand_with_a_group_word_still_gets_its_card(Shop):
    reply = _talk(Shop, "Подними цены на все товары бренда Food Master на 5%", model=FakeModel(_bulk("Food Master", "brand")))
    assert reply.proposal["kind"] == "bulk" and reply.proposal["change"] == "price_percent"


def test_moving_to_a_group_explains_how_groups_work(Shop):
    for said in ("Перенеси категорию Моя полка в группу Продукты", "Перенеси Pepsi в группу Детское"):
        reply = _talk(Shop, said)
        assert reply.proposal is None and "Группы своих категорий" in reply.text, said
    with Shop() as db:
        for said in ("Подними цены на все продукты на 5%", "Подними цены на все сладости и снеки на 5%",
                     "Убери в архив все детские товары", "Сколько товаров в группе Напитки?", "Поставь Pepsi категорию Напитки"):
            assert A.group_change(db, said, "ru") == "", said


# --- API -------------------------------------------------------------------------------------------------------------------------

@pytest.fixture(name="api")
def _api(monkeypatch):
    pytest.importorskip("fastapi")
    pytest.importorskip("httpx")
    from fastapi import FastAPI
    from fastapi.testclient import TestClient

    from app.api import routes_catalog
    from app.api.deps import get_current_user
    from app.core.error_handlers import install_error_handlers
    from app.db.session import get_db
    from tests.admin_login import admin_entry

    admin_entry(monkeypatch)                       # права владельца действуют только на административном входе
    engine = create_engine("sqlite://", connect_args={"check_same_thread": False}, poolclass=StaticPool)
    migrate.upgrade_to_head(engine)
    S = sessionmaker(bind=engine, autoflush=False, autocommit=False)
    with S() as db:
        db.add_all([Product(sku="A", name="Открытка", brand="Не указан", category="Моя полка"),
                    Product(sku="B", name="Рис", brand="Не указан", category="Бакалея")])
        db.commit()

    def session():
        with S() as db:
            yield db

    app = FastAPI()
    install_error_handlers(app)
    app.include_router(routes_catalog.router)
    app.dependency_overrides[get_db] = session
    client = TestClient(app, base_url="http://localhost")
    client.Session = S

    def login(role, listener="admin"):
        app.dependency_overrides[get_current_user] = lambda: CurrentUser(id="u1", username="u", role=role,
                                                                        session_listener=listener)
    client.login = login
    yield client
    engine.dispose()


URL = "/api/v1/catalog/category-groups"


def test_api_needs_login_and_only_the_owner_changes_groups(api):
    assert api.get(URL).status_code == 401 and api.put(URL, json={"category": "Моя полка", "group": "food"}).status_code == 401
    for role in (Role.MERCHANDISER, Role.ANALYST):
        api.login(role)
        assert api.get(URL).json() == {"own": {}}
        assert api.put(URL, json={"category": "Моя полка", "group": "food"}).status_code == 403
    api.login(Role.ADMIN, "public")
    assert api.put(URL, json={"category": "Моя полка", "group": "food"}).status_code == 403, "сеанс открыт не на входе владельца"
    with api.Session() as db:
        assert db.query(CategoryGroupORM).count() == 0


def test_api_saves_the_group_and_writes_the_journal_once(api):
    api.login(Role.ADMIN)
    for _ in range(2):                                   # второй раз ничего не меняется — и записи в журнале нет
        res = api.put(URL, json={"category": " Моя полка ", "group": "food"})
        assert res.status_code == 200 and res.json() == {"own": {"Моя полка": "food"}}
    assert api.get(URL).json() == {"own": {"Моя полка": "food"}}
    with api.Session() as db:
        rows = db.query(AuditEvent).filter(AuditEvent.action == "catalog.category_group_changed").all()
        assert len(rows) == 1 and rows[0].target_id == "Моя полка"
        assert db.query(Product).filter(Product.category == "Моя полка").count() == 1, "товары не меняются"


@pytest.mark.parametrize("category,group,code", [
    ("Моя полка", "nope", "category_group_unknown"), ("Бакалея", "drinks", "category_group_fixed"),
    ("Без категории", "drinks", "category_group_fixed"), ("Такой нет", "drinks", "category_not_found")])
def test_api_refusals_have_codes_and_change_nothing(api, category, group, code):
    api.login(Role.ADMIN)
    res = api.put(URL, json={"category": category, "group": group})
    assert res.status_code == 422 and res.json()["code"] == code
    assert api.get(URL).json() == {"own": {}}
    for lang in ("ru", "uz", "uz-cyrl", "en"):
        assert f'"server.{code}"' in (FRONT / f"i18n.{lang}.js").read_text(encoding="utf-8")
