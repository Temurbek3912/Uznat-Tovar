"""Отметка «цена примерная, не настоящая» у товара.

* ``products.price_is_demo`` — цену поставила программа для показа (``scripts/enrich_open_catalog.py --demo-prices``),
  а не магазин. В карточке покупателя рядом с такой ценой пишется, что она примерная (решение владельца 05.12.2026:
  примерные цены разрешены, но только с явной подписью). Магазин вписал свою цену — отметка снимается.

Существующие строки не меняются: NULL — цена не примерная (магазин вписал её сам или цены нет).

Revision ID: 0013
Revises: 0012
Create Date: 2026-12-05
"""
from __future__ import annotations

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

revision: str = "0013"
down_revision: str | Sequence[str] | None = "0012"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None


def upgrade() -> None:
    with op.batch_alter_table("products") as batch:
        batch.add_column(sa.Column("price_is_demo", sa.Boolean(), nullable=True))


def downgrade() -> None:
    with op.batch_alter_table("products") as batch:
        batch.drop_column("price_is_demo")
