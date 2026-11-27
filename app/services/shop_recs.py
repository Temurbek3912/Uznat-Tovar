"""
Рекомендации покупателю на карточке товара (задание владельца 2026-11-27):

  * «Похожие товары» — по виду: средний вектор фото товара из индекса каталога (тот же, по которому узнаётся товар) против средних
    векторов других товаров; не хватает (нет индекса, мало товаров с фото) — добираются товары той же категории;
  * «С этим смотрят» — по журналу действий покупателей (app/services/shop_events.py): товары, которые открывали в одной вкладке
    вместе с этим. Показываются, только когда данных хватает: пара встречалась хотя бы в TOGETHER_MIN_VISITS разных вкладках.

Только товары каталога (не в архиве). Индекс читается с диска один раз и перечитывается, когда файл изменился; если индекс не
читается (нет FAISS, файл повреждён) — «похожие» только по категории, страница покупателя работает как обычно.
"""
from __future__ import annotations

import logging
import threading
from datetime import timedelta
from pathlib import Path

import numpy as np
from sqlalchemy import func

from app.core.security import utcnow
from app.db.models import PRODUCT_ARCHIVED, Product, ShopEventORM
from app.services import shop_events

logger = logging.getLogger(__name__)

LIMIT = 6
MIN_SIMILAR = 0.5               # сходство средних векторов ниже — уже не «похож», а просто другой товар
TOGETHER_MIN_VISITS = 2         # «с этим смотрят» — пара товаров встречалась хотя бы в стольких разных вкладках
TOGETHER_DAYS = shop_events.KEEP_DAYS

_lock = threading.Lock()
_cache: dict = {"key": None, "ids": [], "matrix": None}


def _index_path() -> Path | None:
    from app.core.config import get_settings, resolve_project_path
    settings = get_settings()
    path = settings.matcher.index_path if settings.matcher else ""
    return resolve_project_path(path) if path else None


def _file_key(path: Path):
    for candidate in (path, Path(str(path) + ".npz")) if path.suffix != ".npz" else (path,):
        try:
            st = candidate.stat()
            return str(candidate), st.st_size, st.st_mtime_ns
        except OSError:
            continue
    return None


def _load_centroids(path: Path) -> tuple[list[str], np.ndarray | None]:
    """Средний (нормированный) вектор каждого товара в индексе."""
    from app.pipeline.matcher import FaissCatalogIndex, NumpyCatalogIndex
    if path.suffix != ".npz" and path.exists():
        index = FaissCatalogIndex.load(str(path))
        total = index._index.ntotal
        vectors = index._index.reconstruct_n(0, total) if total else np.zeros((0, index.dimension), np.float32)
    else:
        index = NumpyCatalogIndex.load(str(path))          # путь без .npz — NumpyCatalogIndex сам допишет
        vectors = np.stack(index._vectors) if index._vectors else np.zeros((0, 1), np.float32)
    ids = list(index._ids)
    if not ids:
        return [], None
    order: dict[str, list[int]] = {}
    for row, pid in enumerate(ids):
        order.setdefault(pid, []).append(row)
    names = list(order)
    matrix = np.stack([vectors[rows].mean(axis=0) for rows in order.values()]).astype(np.float32)
    matrix /= np.maximum(np.linalg.norm(matrix, axis=1, keepdims=True), 1e-9)
    return names, matrix


def centroids(path: Path | None = None) -> tuple[list[str], np.ndarray | None]:
    path = path if path is not None else _index_path()
    key = _file_key(path) if path is not None else None
    if key is None:
        return [], None
    with _lock:
        if _cache["key"] != key:
            try:
                _cache["ids"], _cache["matrix"] = _load_centroids(path)
            except Exception as exc:  # noqa: BLE001 — без индекса «похожие» по категории
                logger.warning("Похожие товары: индекс не прочитан (%s)", exc)
                _cache["ids"], _cache["matrix"] = [], None
            _cache["key"] = key
        return _cache["ids"], _cache["matrix"]


def _active_ids(db, ids) -> set[str]:
    ids = list(ids)
    if not ids:
        return set()
    return {r[0] for r in db.query(Product.id).filter(Product.id.in_(ids), Product.status != PRODUCT_ARCHIVED).all()}


def similar(db, product: Product, limit: int = LIMIT, path: Path | None = None) -> list[str]:
    """id похожих товаров: сначала по виду (индекс), потом той же категории."""
    out: list[str] = []
    ids, matrix = centroids(path)
    if matrix is not None and product.id in ids:
        own = ids.index(product.id)
        scores = matrix @ matrix[own]
        ranked = [ids[i] for i in np.argsort(-scores) if i != own and scores[i] >= MIN_SIMILAR][: limit * 3]
        alive = _active_ids(db, ranked)
        out = [pid for pid in ranked if pid in alive][:limit]
    if len(out) < limit and product.category:
        rows = (db.query(Product.id).filter(Product.category == product.category, Product.status != PRODUCT_ARCHIVED,
                                            Product.id != product.id, Product.id.notin_(out or [""]))
                .order_by(func.lower(Product.name), Product.sku).limit(limit - len(out)).all())
        out += [r[0] for r in rows]
    return out


def together(db, product_id: str, limit: int = LIMIT, min_visits: int = TOGETHER_MIN_VISITS) -> list[str]:
    """id товаров, которые смотрели в тех же вкладках, что и этот (не меньше min_visits вкладок на пару)."""
    since = utcnow() - timedelta(days=TOGETHER_DAYS)
    seen = (db.query(ShopEventORM.visit).filter(ShopEventORM.at >= since, ShopEventORM.product_id == product_id,
                                                ShopEventORM.visit.isnot(None), ShopEventORM.kind.in_(shop_events.PRODUCT_KINDS))
            .distinct())
    visits = func.count(func.distinct(ShopEventORM.visit))
    rows = (db.query(ShopEventORM.product_id, visits)
            .filter(ShopEventORM.at >= since, ShopEventORM.visit.in_(seen), ShopEventORM.product_id.isnot(None),
                    ShopEventORM.product_id != product_id, ShopEventORM.kind.in_(shop_events.PRODUCT_KINDS))
            .group_by(ShopEventORM.product_id).having(visits >= min_visits)
            .order_by(visits.desc(), ShopEventORM.product_id).limit(limit * 3).all())
    alive = _active_ids(db, [r[0] for r in rows])
    return [r[0] for r in rows if r[0] in alive][:limit]
