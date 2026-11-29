"""
Действия покупателей на странице «Узнать товар» (задание владельца 2026-11-27) — для сводки владельцу «что ищут, чего нет в базе,
что узнаётся плохо» и для рекомендации покупателю «с этим смотрят».

Одна строка на действие (KINDS): открыл страницу (open), открыл список товаров (list), снял фото (photo), штрихкод (barcode —
найден на фото или набран в поиске), искал (search — текст поиска и сколько нашлось), открыл карточку (card), нажал рекомендацию
(rec — similar | together); язык страницы. Обезличено (D-10, D-10а): ни адреса, ни устройства, ни фото. visit — случайный номер
вкладки браузера, его придумывает страница; он живёт, пока вкладка открыта, и нужен только чтобы сказать «эти товары смотрели
вместе». Строки старше KEEP_DAYS удаляются сами — не чаще раза в час, при очередной записи.

Запись не должна мешать покупателю: любая ошибка здесь — только строка в журнале программы.
"""
from __future__ import annotations

import logging
import re
import threading
import time
from collections import Counter
from datetime import datetime, timedelta

from app.core import text_search
from app.core.security import utcnow
from app.db.models import ShopEventORM
from app.services.barcode import normalize_code

logger = logging.getLogger(__name__)

KEEP_DAYS = 90                 # как сканы (app/services/scan_log.py)
PURGE_EVERY = 3600.0
KINDS = ("open", "list", "photo", "barcode", "search", "card", "rec")
SOURCES = {"barcode": ("photo", "typed"), "rec": ("similar", "together")}
LANGS = ("ru", "uz", "uz-Cyrl", "en")
QUERY_MAX = 60
VISIT_RE = re.compile(r"^[A-Za-z0-9]{8,24}$")
PRODUCT_KINDS = ("photo", "barcode", "card", "rec")      # действия, после которых покупатель видел товар
BARCODE_RE = re.compile(r"^\d{8,14}$")

_lock = threading.Lock()
_last_purge = 0.0


def clean_query(text) -> str:
    """Текст поиска для журнала: как его сравнивает поиск (регистр, ё/е, апострофы), без лишних пробелов, до QUERY_MAX знаков."""
    return text_search.normalize(str(text or ""))[:QUERY_MAX].strip()


def private_text(text: str) -> bool:
    """Похоже на личные данные, а не на поиск товара: адрес почты или длинный номер (телефон, карта), который не штрихкод.
    Узбекский телефон с кодом 998 (12 цифр) отбрасывается, даже если случайно сошлась контрольная цифра штрихкода."""
    if "@" in text:
        return True
    digits = re.sub(r"\D", "", text)
    if len(digits) < 7:
        return False
    return (len(digits) == 12 and digits.startswith("998")) or not BARCODE_RE.match(text) or normalize_code(text) is None


def clean_visit(visit) -> str | None:
    visit = str(visit or "")
    return visit if VISIT_RE.match(visit) else None


def make_row(kind: str, *, lang=None, visit=None, product_id=None, query=None, found=None, source=None,
             now: datetime | None = None) -> ShopEventORM | None:
    """Проверенная строка журнала; неизвестное действие — None. Лишнее отбрасывается, а не сохраняется."""
    if kind not in KINDS:
        return None
    if source not in SOURCES.get(kind, ()):
        source = None
    query = clean_query(query) if kind in ("search", "barcode") and query else None
    if query and (private_text(query) or (kind == "barcode" and not BARCODE_RE.match(query))):
        query = None
    return ShopEventORM(at=now or utcnow(), kind=kind, lang=lang if lang in LANGS else None, visit=clean_visit(visit),
                        product_id=str(product_id)[:64] if product_id else None, query=query or None,
                        found=max(0, min(int(found), 10_000)) if isinstance(found, int) else None, source=source)


def purge_old(db, now: datetime | None = None) -> int:
    cutoff = (now or utcnow()) - timedelta(days=KEEP_DAYS)
    return db.query(ShopEventORM).filter(ShopEventORM.at < cutoff).delete(synchronize_session=False)


def record(db, kind: str, *, now: datetime | None = None, clock=time.monotonic, **fields) -> bool:
    """Записать действие покупателя. Ошибка не поднимается; True — записано."""
    global _last_purge
    try:
        now = now or utcnow()
        row = make_row(kind, now=now, **fields)
        if row is None:
            return False
        db.add(row)
        with _lock:
            due = clock() - _last_purge >= PURGE_EVERY or _last_purge == 0.0
            if due:
                _last_purge = clock()
        if due:
            purge_old(db, now)
        db.commit()
        return True
    except Exception:  # noqa: BLE001 — журнал действий необязателен
        logger.exception("Действие покупателя не записано")
        try:
            db.rollback()
        except Exception:  # noqa: BLE001
            pass
        return False


def last_searches(rows) -> list:
    """Поиск — по буквам: «мол», «моло», «молоко». В счёт идёт только последнее слово человека: строка поиска, которую в той же
    вкладке потом дописали (следующий поиск начинается с неё), отбрасывается. rows — по времени."""
    kept, by_visit = [], {}
    for r in rows:
        prev = by_visit.get(r.visit) if r.visit else None
        if prev is not None and r.query.startswith(prev.query):
            kept.remove(prev)
        kept.append(r)
        if r.visit:
            by_visit[r.visit] = r
    return kept


def searches(db, since: datetime) -> list:
    rows = (db.query(ShopEventORM.visit, ShopEventORM.query, ShopEventORM.found, ShopEventORM.at)
            .filter(ShopEventORM.at >= since, ShopEventORM.kind == "search", ShopEventORM.query.isnot(None))
            .order_by(ShopEventORM.at).all())
    return last_searches(rows)


def counts(db, since: datetime) -> dict:
    """Сколько действий каждого вида, сколько вкладок (посещений) и на каком языке."""
    rows = db.query(ShopEventORM.kind, ShopEventORM.visit, ShopEventORM.lang).filter(ShopEventORM.at >= since).all()
    kinds = Counter(r.kind for r in rows)
    visits: dict[str, str | None] = {}
    for r in rows:
        if r.visit:
            visits.setdefault(r.visit, None)
            if r.lang:
                visits[r.visit] = r.lang
    langs = Counter(lang for lang in visits.values() if lang)
    return {"visits": len(visits), "kinds": {k: kinds[k] for k in KINDS}, "langs": {k: langs[k] for k in LANGS if langs[k]}}


def views(db, since: datetime) -> Counter:
    """Сколько раз покупатели видели каждый товар (фото, штрихкод, карточка, рекомендация)."""
    rows = (db.query(ShopEventORM.product_id).filter(ShopEventORM.at >= since, ShopEventORM.product_id.isnot(None),
                                                     ShopEventORM.kind.in_(PRODUCT_KINDS)).all())
    return Counter(r.product_id for r in rows)


def started(db) -> bool:
    return db.query(ShopEventORM.id).first() is not None
