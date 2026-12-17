"""
Связка с CRM (ShopBase, папка crm/): чистая логика без базы и без FastAPI — проверяется tests/test_crm_link.py.

Как товары CRM попадают в «Узнать товар». CRM — главный источник: название, цена, категория, штрихкод и фото товара правятся
там, а сюда приходят копией (POST /api/v1/integration/crm/products). Товар из CRM получает артикул вида «crm-<номер в CRM>»:
по нему повторная выгрузка находит уже созданный товар, а ответ распознавания сразу говорит, какой это товар в CRM.
Новые колонки и миграции для этого не нужны — артикул и так уникален и никогда не меняется (routes_catalog.ProductUpdate).

Доступ — не по входу сотрудника, а по общему секрету CRM_INTEGRATION_TOKEN (заголовок X-Integration-Token): CRM ходит
сервер-сервер, у неё нет пароля и второго фактора. Секрет не задан — связка выключена целиком (503), а не открыта.
"""
from __future__ import annotations

import hmac
import re

CRM_SKU_PREFIX = "crm-"
TOKEN_HEADER = "X-Integration-Token"
MIN_TOKEN_LEN = 16               # короткий секрет легко подобрать: такой считается «не задан», связка остаётся выключенной

_SKU_RE = re.compile(r"^crm-([1-9][0-9]{0,9})$")


class CrmLinkError(Exception):
    """Ошибка входных данных от CRM: code — машинный код для ответа API, message — текст для журнала CRM."""

    def __init__(self, code: str, message: str):
        super().__init__(message)
        self.code, self.message = code, message


def crm_sku(crm_id: int | str) -> str:
    """Номер товара в CRM -> артикул в «Узнать товар». Номер — целое > 0 (AUTO_INCREMENT в MariaDB)."""
    try:
        number = int(str(crm_id).strip())
    except ValueError:
        raise CrmLinkError("crm_id_invalid", "Номер товара CRM должен быть целым числом.") from None
    if number <= 0 or number > 9_999_999_999:
        raise CrmLinkError("crm_id_invalid", "Номер товара CRM должен быть целым числом больше нуля.")
    return f"{CRM_SKU_PREFIX}{number}"


def crm_id_of(sku: str | None) -> int | None:
    """Артикул -> номер товара в CRM; None, если товар заведён не из CRM (вручную в «Узнать товар»)."""
    match = _SKU_RE.match(sku or "")
    return int(match.group(1)) if match else None


def menu_url(raw: str | None) -> str | None:
    """Адрес CRM для пункта меню: только http(s)://… без пробелов и кавычек, без «/» в конце; иначе None (пункта нет)."""
    url = (raw or "").strip()
    if not re.fullmatch(r"https?://[^\s\"'<>]+", url, flags=re.IGNORECASE):
        return None
    return url.rstrip("/")


def token_state(expected: str | None) -> str:
    """«off» — секрет не задан или слишком короткий (связка выключена), «on» — можно проверять запросы."""
    return "on" if expected and len(expected.strip()) >= MIN_TOKEN_LEN else "off"


def token_ok(expected: str | None, given: str | None) -> bool:
    """Секрет из запроса совпадает с настроенным. Сравнение за постоянное время; выключенная связка не пускает никого."""
    if token_state(expected) != "on" or not given:
        return False
    return hmac.compare_digest(expected.strip().encode("utf-8"), given.strip().encode("utf-8"))


def parse_active(value: str | None) -> bool | None:
    """Поле active из формы CRM: «1»/«0» (как is_active в MariaDB); пусто — не менять."""
    text = (value or "").strip().lower()
    if text == "":
        return None
    if text in ("1", "true", "yes", "on"):
        return True
    if text in ("0", "false", "no", "off"):
        return False
    raise CrmLinkError("active_invalid", "Поле active: 1 — товар продаётся, 0 — снят с продажи.")


def _crm_product(product: dict | None, sku_by_id: dict[str, str]) -> dict | None:
    """Товар из ответа распознавания -> {crm_id, name, score}; товар не из CRM -> None (CRM его не продаёт)."""
    if not product:
        return None
    crm_id = crm_id_of(sku_by_id.get(str(product.get("id") or "")))
    if crm_id is None:
        return None
    return {"crm_id": crm_id, "name": product.get("name") or "", "score": product.get("score")}


def map_identify(result: dict, sku_by_id: dict[str, str]) -> dict:
    """Ответ «Узнать товар» (identify_service / run_identify) -> короткий ответ для кассы CRM.

    status:
      matched   — уверенно узнан товар CRM: crm_id готов к добавлению в корзину;
      uncertain — похоже на несколько товаров: candidates (только товары CRM, лучший первым) — пусть продавец выберет;
      unknown   — не узнан или узнан товар, которого нет в CRM (заведён вручную в «Узнать товар»);
      empty_catalog — в «Узнать товар» ещё нет ни одного товара (не выгружали каталог из CRM).
    Товар не из CRM никогда не выдаётся за товар CRM: на кассе его нельзя продать.
    """
    status = str(result.get("status") or "unknown")
    best = _crm_product(result.get("product"), sku_by_id)
    candidates: list[dict] = []
    for item in result.get("candidates") or []:
        mapped = _crm_product(item, sku_by_id)
        if mapped and all(c["crm_id"] != mapped["crm_id"] for c in candidates):
            candidates.append(mapped)
    if status == "empty_catalog":
        return {"status": "empty_catalog", "product": None, "candidates": [], "by": result.get("by")}
    if status == "matched" and best is not None:
        out_status = "matched"
    elif best is not None or candidates:
        out_status = "uncertain"
        if best is not None:                     # лучший вариант — первым, без повтора ниже
            candidates = [best, *[c for c in candidates if c["crm_id"] != best["crm_id"]]]
        best = None
    else:
        out_status = "unknown"
    return {"status": out_status, "product": best, "candidates": candidates[:5], "by": result.get("by")}
