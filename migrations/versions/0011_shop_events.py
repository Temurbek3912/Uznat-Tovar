"""Действия покупателей на странице «Узнать товар» (задание владельца 2026-11-27).

* ``shop_events`` — одна строка на действие: открыл страницу или список, снял фото, штрихкод, искал (текст поиска), открыл
  карточку, нажал рекомендацию; язык страницы. Обезличено: без адреса, устройства и фото; visit — случайный номер вкладки
  (для «с этим смотрят»). Строки старше 90 дней удаляются сами (app/services/shop_events.py).

Revision ID: 0011
Revises: 0010
Create Date: 2026-11-27
"""
from __future__ import annotations

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

revision: str = "0011"
down_revision: str | Sequence[str] | None = "0010"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None


def upgrade() -> None:
    op.create_table(
        "shop_events",
        sa.Column("id", sa.String(), nullable=False),
        sa.Column("at", sa.DateTime(), nullable=False),
        sa.Column("kind", sa.String(length=16), nullable=False),
        sa.Column("lang", sa.String(length=8), nullable=True),
        sa.Column("visit", sa.String(length=24), nullable=True),
        sa.Column("product_id", sa.String(), nullable=True),
        sa.Column("query", sa.String(length=60), nullable=True),
        sa.Column("found", sa.Integer(), nullable=True),
        sa.Column("source", sa.String(length=16), nullable=True),
        sa.PrimaryKeyConstraint("id"),
    )
    op.create_index("ix_shop_events_at", "shop_events", ["at"])
    op.create_index("ix_shop_events_visit", "shop_events", ["visit"])
    op.create_index("ix_shop_events_product_id", "shop_events", ["product_id"])


def downgrade() -> None:
    op.drop_index("ix_shop_events_product_id", table_name="shop_events")
    op.drop_index("ix_shop_events_visit", table_name="shop_events")
    op.drop_index("ix_shop_events_at", table_name="shop_events")
    op.drop_table("shop_events")
