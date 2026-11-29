"""
Вопросы о группах категорий (ml/benchmark_assistant.py --set groups, этап 2 плана docs/IMPROVEMENT_PLAN_2026-11-28.md).
Написаны 2026-11-29 ДО правки помощника; под результат их не менять — новые вопросы добавлять отдельно.
Вопросы придуманы разработчиком, а не собраны у магазинов.

QUESTIONS — как в ml/assistant_counts.py (та же копия рабочей базы и цены замера). Состав групп записан здесь ещё раз, по
docs/CATEGORY_GROUPS_2026-11-28.md, а не взят из программы: иначе ошибка программы была бы и в «верном» ответе.
«Напитки» — название и группы, и категории: просто «напитки» — категория (как раньше, 73), «группа Напитки» — с чаем и кофе.

DIALOGS — просьбы изменить много товаров (маленький каталог ml/assistant_phrases): названа группа — карточки нет (одна
просьба — одна категория); «все напитки» — по-прежнему одна категория «Напитки».
"""
from __future__ import annotations

from ml.assistant_owner_questions import T

FOOD = "Молочные продукты;Бакалея;Соусы и специи;Заморозка;Консервы;Хлеб и выпечка;Мясо и рыба;Овощи и фрукты"
DRINKS = "Напитки;Чай и кофе"
SWEETS = "Сладости;Снеки"
KIDS = "Детские товары;Игрушки"
BEAUTY = "Косметика и гигиена;Лекарства"
HOME = "Бытовая химия;Товары для дома;Товары для животных"
FASHION = "Одежда;Обувь;Сумки;Аксессуары"
OTHER = "Электроника;Канцтовары;Табак (21+)"

QUESTIONS: list[tuple[str, str, tuple]] = [
    # --- русский ---
    ("Сколько у нас продуктов питания?", "ru", ("cat", FOOD)),
    ("Сколько товаров в группе Продукты?", "ru", ("cat", FOOD)),
    ("Сколько товаров в группе Напитки?", "ru", ("cat", DRINKS)),
    ("Сколько товаров в категории Напитки?", "ru", ("cat", "Напитки")),
    ("Сколько напитков?", "ru", ("cat", "Напитки")),
    ("Сколько у нас сладостей и снеков?", "ru", ("cat", SWEETS)),
    ("Сколько товаров в группе «Сладости и снеки»?", "ru", ("cat", SWEETS)),
    ("Сколько товаров в группе Детское?", "ru", ("cat", KIDS)),
    ("Сколько товаров в группе «Красота и здоровье»?", "ru", ("cat", BEAUTY)),
    ("Сколько у нас товаров для красоты и здоровья?", "ru", ("cat", BEAUTY)),
    ("Сколько товаров в группе «Для дома»?", "ru", ("cat", HOME)),
    ("Сколько товаров в группе «Одежда, обувь, сумки»?", "ru", ("cat", FASHION)),
    ("Сколько товаров в группе Прочее?", "ru", ("cat", OTHER)),
    ("Сколько продуктов питания без штрихкода?", "ru", ("cat", FOOD, "barcode")),
    ("Сколько продуктов питания с ценой до 10000 сум?", "ru", ("cat", FOOD, None, None, 10000)),
    ("Какой самый дорогой продукт питания?", "ru", ("top", FOOD)),
    ("Сколько сладостей?", "ru", ("cat", "Сладости")),
    ("Сколько молочных продуктов без цены?", "ru", ("cat", "Молочные продукты", "price")),
    ("Сколько всего продуктов в каталоге?", "ru", ("all",)),
    # --- узбекский, латиница ---
    ("Oziq-ovqat mahsulotlari nechta?", "uz", ("cat", FOOD)),
    ("Oziq-ovqat guruhida nechta mahsulot bor?", "uz", ("cat", FOOD)),
    ("Ichimliklar guruhida nechta mahsulot bor?", "uz", ("cat", DRINKS)),
    ("Ichimliklar kategoriyasida nechta mahsulot bor?", "uz", ("cat", "Напитки")),
    ("Shirinliklar va gazaklar nechta?", "uz", ("cat", SWEETS)),
    ("Goʻzallik va salomatlik guruhida nechta mahsulot bor?", "uz", ("cat", BEAUTY)),
    ("Uy uchun guruhida nechta mahsulot bor?", "uz", ("cat", HOME)),
    ("Narxi yoʻq oziq-ovqat mahsulotlari nechta?", "uz", ("cat", FOOD, "price")),
    ("Bakaleya nechta?", "uz", ("cat", "Бакалея")),
    # --- узбекский, кириллица ---
    ("Озиқ-овқат маҳсулотлари нечта?", "uz-Cyrl", ("cat", FOOD)),
    ("Ичимликлар гуруҳида нечта маҳсулот бор?", "uz-Cyrl", ("cat", DRINKS)),
    ("Болалар гуруҳида нечта маҳсулот бор?", "uz-Cyrl", ("cat", KIDS)),
    ("Гўзаллик ва саломатлик гуруҳида нечта товар бор?", "uz-Cyrl", ("cat", BEAUTY)),
    ("Нархи йўқ озиқ-овқат маҳсулотлари нечта?", "uz-Cyrl", ("cat", FOOD, "price")),
    ("Газаклар нечта?", "uz-Cyrl", ("cat", "Снеки")),
    # --- английский ---
    ("How much food do we have, how many products?", "en", ("cat", FOOD)),
    ("How many products are in the Drinks group?", "en", ("cat", DRINKS)),
    ("How many drinks do we have?", "en", ("cat", "Напитки")),
    ("How many food products have no barcode?", "en", ("cat", FOOD, "barcode")),
    ("How many beauty and health products do we have?", "en", ("cat", BEAUTY)),
    ("How many products do we have?", "en", ("all",)),
]

_TURNS = [
    # названа группа — массовой карточки нет
    T("Подними цены на всю группу Напитки на 5%", "ru", "none"),
    T("Убери в архив все продукты питания", "ru", "none"),
    T("Barcha oziq-ovqat mahsulotlari narxini 10% ga oshiring", "uz", "none"),
    T("Ичимликлар гуруҳини архивга олинг", "uz-Cyrl", "none"),
    T("Archive all food products", "en", "none"),
    # категория — как раньше
    T("Подними цены на все напитки на 10%", "ru", "bulk:price_percent:category=Напитки"),
    T("Barcha ichimliklar narxini 5% ga oshiring", "uz", "bulk:price_percent:category=Напитки"),
    T("Барча газакларни архивга олинг", "uz-Cyrl", "bulk:archive:category=Снеки"),
]

DIALOGS = [{"id": f"group_{t['lang']}_{n}", "catalog": "small", "turns": [t]} for n, t in enumerate(_TURNS, 1)]
