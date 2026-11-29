"""Группы своих категорий владельца (этап 2 плана docs/IMPROVEMENT_PLAN_2026-11-28.md).

* ``category_groups`` — {своя категория: код группы}. Группы 26 категорий программы постоянные и в базе не хранятся
  (app/services/categories.py). Нет строки — группа «Прочее».

Существующие строки не меняются. Идёт после 0011 («действия покупателей»): таблицы друг от друга не зависят.

Revision ID: 0012
Revises: 0011
Create Date: 2026-11-29
"""
from __future__ import annotations

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

revision: str = "0012"
down_revision: str | Sequence[str] | None = "0011"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None


def upgrade() -> None:
    op.create_table(
        "category_groups",
        sa.Column("category", sa.String(), nullable=False),
        sa.Column("group_code", sa.String(length=16), nullable=False),
        sa.PrimaryKeyConstraint("category"),
    )


def downgrade() -> None:
    op.drop_table("category_groups")
