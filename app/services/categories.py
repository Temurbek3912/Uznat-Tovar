"""
Единый список категорий товаров (задание владельца 2026-11-27: «оптимизировать классы» = навести порядок в категориях).

Одна категория = один вид товара (app/services/product_kinds.py): «Сладости» — это вид `sweets`, «Обувь» — `footwear`. Так вид,
который назвала модель по фото, сразу превращается в категорию каталога, а категория — в вид.

В базе категория хранится по-русски (как и раньше: «Сладости»). На странице её подпись переводится на язык покупателя —
словари страниц, ключи `category.<код>` (frontend/i18n.*.js); здесь переводы — для программы (помощник, замеры, тесты).
Свои категории владельца (не из списка) остаются как есть и не переводятся.

Порядок — как у видов: от частых в продуктовом магазине к редким.

Группы (этап 2 плана, согласованы владельцем 2026-11-28, docs/CATEGORY_GROUPS_2026-11-28.md): 8 крупных групп сверху, внутри —
эти 26 категорий. В товаре хранится только категория; группу программа вычисляет по ней. Свои категории владельца — в группе
«Прочее» или в той, которую он выбрал (app/services/category_groups.py). «Без категории» ни в одну группу не входит.
"""
from __future__ import annotations

from dataclasses import dataclass

from app.services.open_product_details import TOBACCO_CATEGORY

DEFAULT_CATEGORY = "Без категории"          # то же, что в catalog_upload / catalog_import


@dataclass(frozen=True)
class Category:
    kind: str       # код вида (product_kinds.KIND_IDS)
    ru: str         # так хранится в базе
    uz: str         # узбекский, латиница
    uz_cyrl: str    # узбекский, кириллица
    en: str


CATEGORIES: tuple[Category, ...] = (
    Category("drink", "Напитки", "Ichimliklar", "Ичимликлар", "Drinks"),
    Category("dairy", "Молочные продукты", "Sut mahsulotlari", "Сут маҳсулотлари", "Dairy"),
    Category("sweets", "Сладости", "Shirinliklar", "Ширинликлар", "Sweets"),
    Category("snack", "Снеки", "Gazaklar", "Газаклар", "Snacks"),
    Category("tea_coffee", "Чай и кофе", "Choy va qahva", "Чой ва қаҳва", "Tea and coffee"),
    Category("grocery", "Бакалея", "Bakaleya", "Бакалея", "Groceries"),
    Category("sauce", "Соусы и специи", "Souslar va ziravorlar", "Соуслар ва зираворлар", "Sauces and spices"),
    Category("canned", "Консервы", "Konservalar", "Консервалар", "Canned food"),
    Category("bakery", "Хлеб и выпечка", "Non va pishiriqlar", "Нон ва пишириқлар", "Bread and bakery"),
    Category("meat_fish", "Мясо и рыба", "Goʻsht va baliq", "Гўшт ва балиқ", "Meat and fish"),
    Category("fruit_veg", "Овощи и фрукты", "Meva va sabzavotlar", "Мева ва сабзавотлар", "Fruit and vegetables"),
    Category("frozen", "Заморозка", "Muzlatilgan mahsulotlar", "Музлатилган маҳсулотлар", "Frozen food"),
    Category("baby", "Детские товары", "Bolalar uchun", "Болалар учун", "Baby products"),
    Category("medicine", "Лекарства", "Dori-darmonlar", "Дори-дармонлар", "Medicine"),
    Category("cosmetics", "Косметика и гигиена", "Kosmetika va gigiyena", "Косметика ва гигиена", "Cosmetics and hygiene"),
    Category("cleaning", "Бытовая химия", "Maishiy kimyo", "Маиший кимё", "Household chemicals"),
    Category("home", "Товары для дома", "Uy-roʻzgʻor buyumlari", "Уй-рўзғор буюмлари", "Household goods"),
    Category("pet", "Товары для животных", "Hayvonlar uchun", "Ҳайвонлар учун", "Pet supplies"),
    Category("clothing", "Одежда", "Kiyim-kechak", "Кийим-кечак", "Clothing"),
    Category("footwear", "Обувь", "Poyabzal", "Пойабзал", "Footwear"),
    Category("bags", "Сумки", "Sumkalar", "Сумкалар", "Bags"),
    Category("accessories", "Аксессуары", "Aksessuarlar", "Аксессуарлар", "Accessories"),
    Category("electronics", "Электроника", "Elektronika", "Электроника", "Electronics"),
    Category("stationery", "Канцтовары", "Kanselyariya mollari", "Канцелярия моллари", "Stationery"),
    Category("toy", "Игрушки", "Oʻyinchoqlar", "Ўйинчоқлар", "Toys"),
    Category("tobacco", TOBACCO_CATEGORY, "Tamaki (21+)", "Тамаки (21+)", "Tobacco (21+)"),
)


@dataclass(frozen=True)
class Group:
    code: str                   # код группы: ключ group_name.<код> в словарях страниц и значение в базе
    ru: str
    uz: str
    uz_cyrl: str
    en: str
    kinds: tuple[str, ...]      # виды категорий внутри, в порядке показа


GROUPS: tuple[Group, ...] = (
    Group("food", "Продукты", "Oziq-ovqat", "Озиқ-овқат", "Food",
          ("dairy", "grocery", "sauce", "frozen", "canned", "bakery", "meat_fish", "fruit_veg")),
    Group("drinks", "Напитки", "Ichimliklar", "Ичимликлар", "Drinks", ("drink", "tea_coffee")),
    Group("sweets", "Сладости и снеки", "Shirinliklar va gazaklar", "Ширинликлар ва газаклар", "Sweets and snacks",
          ("sweets", "snack")),
    Group("kids", "Детское", "Bolalar mahsulotlari", "Болалар маҳсулотлари", "Kids", ("baby", "toy")),
    Group("beauty", "Красота и здоровье", "Goʻzallik va salomatlik", "Гўзаллик ва саломатлик", "Beauty and health",
          ("cosmetics", "medicine")),
    Group("household", "Для дома", "Uy uchun", "Уй учун", "For home", ("cleaning", "home", "pet")),
    Group("fashion", "Одежда, обувь, сумки", "Kiyim, poyabzal, sumkalar", "Кийим, пойабзал, сумкалар",
          "Clothes, shoes, bags", ("clothing", "footwear", "bags", "accessories")),
    Group("other", "Прочее", "Boshqalar", "Бошқалар", "Other", ("electronics", "stationery", "tobacco")),
)
OTHER_GROUP = "other"

RU_BY_KIND: dict[str, str] = {c.kind: c.ru for c in CATEGORIES}
KIND_BY_RU: dict[str, str] = {c.ru: c.kind for c in CATEGORIES}


GROUP_BY_CODE: dict[str, Group] = {g.code: g for g in GROUPS}
GROUP_BY_KIND: dict[str, str] = {kind: g.code for g in GROUPS for kind in g.kinds}


def category_for_kind(kind: str | None) -> str:
    """Вид товара -> категория каталога («sweets» -> «Сладости»); неизвестный вид -> ""."""
    return RU_BY_KIND.get(kind or "", "")


def kind_of_category(category: str | None) -> str:
    """Категория каталога -> вид («Сладости» -> «sweets»); своя категория владельца или «Без категории» -> ""."""
    return KIND_BY_RU.get((category or "").strip(), "")


def is_known(category: str | None) -> bool:
    """Категория есть и это не «Без категории»: её можно брать как образец (соседи, замер)."""
    value = (category or "").strip()
    return bool(value) and value != DEFAULT_CATEGORY


def group_of(category: str | None, own: dict[str, str] | None = None) -> str:
    """Группа категории («Бакалея» -> «food»). Своя категория владельца — выбранная им группа (own: {категория: код группы},
    category_groups.own_groups), иначе «Прочее». «Без категории» — "": ни в какой группе."""
    value = (category or "").strip()
    if not is_known(value):
        return ""
    kind = kind_of_category(value)
    if kind:
        return GROUP_BY_KIND[kind]
    code = (own or {}).get(value, "")
    return code if code in GROUP_BY_CODE else OTHER_GROUP


def group_label(code: str, lang: str) -> str:
    """Название группы на языке ru / uz / uz-Cyrl / en."""
    item = GROUP_BY_CODE[code]
    return {"uz": item.uz, "uz-Cyrl": item.uz_cyrl, "en": item.en}.get(lang, item.ru)


def label(category: str | None, lang: str) -> str:
    """Подпись категории на языке ru / uz / uz-Cyrl / en; своя категория владельца — как есть."""
    kind = kind_of_category(category)
    if not kind:
        return (category or "").strip()
    item = next(c for c in CATEGORIES if c.kind == kind)
    return {"uz": item.uz, "uz-Cyrl": item.uz_cyrl, "en": item.en}.get(lang, item.ru)
