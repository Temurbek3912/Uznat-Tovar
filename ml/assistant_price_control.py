"""
Контрольные просьбы о ценах (ml/benchmark_assistant.py --set prices, 2026-11-29). Написаны ДО правки разбора цен, чтобы проверить
помощника на фразах, по которым его не исправляли; под результат их не менять — новые фразы добавлять отдельно.
Формат и маленький каталог — как в ml/assistant_owner_questions.py. Фразы придуманы разработчиком, а не собраны у магазинов.
"""
from __future__ import annotations

from ml.assistant_owner_questions import T

_TURNS = [
    # одна цена, узбекский (кириллица и латиница)
    T("Сникерс нархини 7800 қилинг", "uz-Cyrl", "upd:SNICK:price=7800"),
    T("Фанта нархини 8900 сўм қилиб қўйинг", "uz-Cyrl", "upd:FANTA:price=8900"),
    T("Нутелла нархини 3000 сўмга оширинг", "uz-Cyrl", "upd:NUT:price=48000"),
    T("Пепси нархини 10% га туширинг", "uz-Cyrl", "upd:PEPSI:price=12600"),
    T("Принглс нархини 34 минг сўм қилинг", "uz-Cyrl", "upd:PRING:price=34000"),
    T("Лейс нархини 13000 га ўзгартиринг", "uz-Cyrl", "upd:LAYS:price=13000"),
    T("Кока-кола нархини 700 сўмга камайтиринг", "uz-Cyrl", "upd:COLA:price=8300"),
    T("Snickers narxini 7800 qilib qoʻying", "uz", "upd:SNICK:price=7800"),
    T("Pringles narxini 1500 soʻmga tushiring", "uz", "upd:PRING:price=30500"),
    T("Nutella narxini 10 foizga oshiring", "uz", "upd:NUT:price=49500"),
    T("Pepsi 1,5 l narxini 15500 soʻm qiling", "uz", "upd:PEPSI:price=15500"),
    # все товары бренда или категории
    T("Coca-Cola mahsulotlari narxini 10% ga oshiring", "uz", "bulk:price_percent:brand"),
    T("Coca-Cola mahsulotlarining narxini 300 soʻmga tushiring", "uz", "bulk:price_add:brand"),
    T("Barcha gazaklar narxini 5 foizga tushiring", "uz", "bulk:price_percent:category=Снеки"),
    T("Кока-Кола маҳсулотлари нархини 5% га туширинг", "uz-Cyrl", "bulk:price_percent:brand"),
    T("Coca-Cola товарлари нархини 400 сўмга оширинг", "uz-Cyrl", "bulk:price_add:brand"),
    T("Барча ичимликлар нархини 12000 сўм қилинг", "uz-Cyrl", "bulk:price_set:category=Напитки"),
    T("Подними цены на все товары Coca-Cola на 7%", "ru", "bulk:price_percent:brand"),
    T("Lower prices of all Coca-Cola products by 300", "en", "bulk:price_add:brand"),
    # менять нельзя
    T("Фанта нархини 9000 қилманг", "uz-Cyrl", "none"),
    T("Fanta narxini oshirmang", "uz", "none"),
    T("Спрайт нархини 9000 қилинг", "uz-Cyrl", "none"),
    T("Pepsi narxini 15000 qilsak boʻladimi?", "uz", "none"),
]

DIALOGS = [{"id": f"price_{t['lang']}_{n}", "catalog": "small", "turns": [t]} for n, t in enumerate(_TURNS, 1)]
