"""
Группа своей категории владельца (этап 2 плана, п. 4): по умолчанию «Прочее», владелец может выбрать другую на странице «Товары».

Группы 26 категорий программы постоянные (app/services/categories.py) и здесь не меняются; у «Без категории» группы нет.
Товары при этом не меняются: в товаре хранится только категория.
"""
from __future__ import annotations

from app.db.models import CategoryGroupORM, Product
from app.services import categories


class CategoryGroupError(ValueError):
    def __init__(self, message: str, code: str):
        super().__init__(message)
        self.code = code
        self.message = message           # наш текст для человека


def own_groups(db) -> dict[str, str]:
    """{своя категория: код группы} — только выбранное владельцем; остальные свои категории — «Прочее»."""
    return {row.category: row.group_code for row in db.query(CategoryGroupORM).all()
            if row.group_code in categories.GROUP_BY_CODE}


def set_group(db, category: str, group: str) -> tuple[str, str]:
    """Выбрать группу своей категории: (прежняя группа, новая). Без commit — его делает маршрут вместе с журналом."""
    name = (category or "").strip()
    if group not in categories.GROUP_BY_CODE:
        raise CategoryGroupError("Такой группы нет.", "category_group_unknown")
    if not categories.is_known(name) or categories.kind_of_category(name):
        raise CategoryGroupError("Группу можно выбрать только для своей категории.", "category_group_fixed")
    if db.query(Product.id).filter(Product.category == name).first() is None:
        raise CategoryGroupError("Такой категории нет ни у одного товара.", "category_not_found")
    row = db.get(CategoryGroupORM, name)
    before = categories.group_of(name, {name: row.group_code} if row else {})
    if row is None:
        db.add(CategoryGroupORM(category=name, group_code=group))
    else:
        row.group_code = group
    return before, group
