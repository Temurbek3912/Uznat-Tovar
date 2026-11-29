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
import time
from datetime import timedelta
from pathlib import Path

import numpy as np
from sqlalchemy import func

from app.core.security import utcnow
from app.db.models import PRODUCT_ARCHIVED, Product, ShopEventORM
from app.services import shop_events
from app.services.catalog_upload import DEFAULT_CATEGORY

logger = logging.getLogger(__name__)

LIMIT = 6
MIN_SIMILAR = 0.5               # сходство средних векторов ниже — уже не «похож», а просто другой товар
MIN_OTHER_CATEGORY = 0.65       # товар другой категории советуется, только если похож сильно
TOGETHER_MIN_VISITS = 2         # «с этим смотрят» — пара товаров встречалась хотя бы в стольких разных вкладках
TOGETHER_DAYS = shop_events.KEEP_DAYS

_lock = threading.Lock()
RETRY_SECONDS = 60.0            # индекс не прочитался (например, его как раз записывают) — попробовать снова через минуту
_cache: dict = {"key": None, "ids": [], "matrix": None, "retry_at": None}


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


def _load_centroids(path: Path, excluded: frozenset) -> tuple[list[str], np.ndarray | None]:
    """Средний (нормированный) вектор каждого товара в индексе; excluded — (товар, источник) фото, выведенных из эталонов:
    распознавание их не учитывает, и «похожие» тоже. Сравниваются только векторы из индекса между собой, поэтому, какой
    моделью он построен, не важно."""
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
        if (pid, index._sources[row]) in excluded:
            continue
        order.setdefault(pid, []).append(row)
    if not order:
        return [], None
    names = list(order)
    matrix = np.stack([vectors[rows].mean(axis=0) for rows in order.values()]).astype(np.float32)
    matrix /= np.maximum(np.linalg.norm(matrix, axis=1, keepdims=True), 1e-9)
    return names, matrix


def centroids(path: Path | None = None, excluded: frozenset = frozenset(), clock=time.monotonic):
    """(id товаров, матрица средних векторов) или ([], None), если индекса нет или он не читается."""
    path = path if path is not None else _index_path()
    file_key = _file_key(path) if path is not None else None
    if file_key is None:
        return [], None
    key = (file_key, excluded)
    with _lock:
        retry = _cache["retry_at"] is not None and clock() >= _cache["retry_at"]
        if _cache["key"] != key or retry:
            _cache["retry_at"] = None
            try:
                _cache["ids"], _cache["matrix"] = _load_centroids(path, excluded)
            except Exception as exc:  # noqa: BLE001 — без индекса «похожие» по категории
                logger.warning("Похожие товары: индекс не прочитан (%s)", exc)
                _cache["ids"], _cache["matrix"], _cache["retry_at"] = [], None, clock() + RETRY_SECONDS
            _cache["key"] = key
        return _cache["ids"], _cache["matrix"]


def _active_ids(db, ids) -> set[str]:
    ids = list(ids)
    if not ids:
        return set()
    return {r[0] for r in db.query(Product.id).filter(Product.id.in_(ids), Product.status != PRODUCT_ARCHIVED).all()}


def similar(db, product: Product, limit: int = LIMIT, path: Path | None = None) -> list[str]:
    """id похожих товаров. Сначала — похожие по виду той же категории, затем из других категорий, но только очень похожие
    (MIN_OTHER_CATEGORY: по одному виду к шоколаду советовалась ряженка в похожей упаковке), затем любые той же категории."""
    from app.services.product_images import PhotoRegistry
    category = product.category if product.category and product.category != DEFAULT_CATEGORY else None
    out: list[str] = []
    ids, matrix = centroids(path, frozenset(PhotoRegistry(db).excluded_sources()))
    if matrix is not None and product.id in ids:
        own = ids.index(product.id)
        scores = matrix @ matrix[own]
        ranked = [(ids[i], float(scores[i])) for i in np.argsort(-scores) if i != own and scores[i] >= MIN_SIMILAR]
        categories = dict(db.query(Product.id, Product.category).filter(Product.status != PRODUCT_ARCHIVED).all())
        same = [pid for pid, _ in ranked if category and categories.get(pid) == category]
        other = [pid for pid, score in ranked if pid in categories and pid not in same
                 and (score >= MIN_OTHER_CATEGORY or not category)]
        out = (same + other)[:limit]
    if len(out) < limit and category:
        rows = (db.query(Product.id).filter(Product.category == category, Product.status != PRODUCT_ARCHIVED,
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
