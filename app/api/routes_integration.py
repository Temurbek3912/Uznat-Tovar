"""
Связка с CRM (ShopBase в папке crm/): сервер CRM выгружает сюда товары и спрашивает «что это за товар» по фото с кассы.

  GET  /api/v1/integration/crm/status     связка включена, сколько товаров CRM уже в каталоге
  POST /api/v1/integration/crm/products   создать/обновить товар CRM (форма: crm_id, name, price, category, barcode, active,
                                          photo, photo_changed)
  POST /api/v1/integration/crm/identify   кадр с кассы -> номер товара в CRM (или кандидаты, или «не узнан»)

Доступ — заголовок X-Integration-Token с секретом CRM_INTEGRATION_TOKEN (app/services/crm_link.py). Входа сотрудника здесь
нет: это разговор двух программ одного магазина. Логика соответствия товаров — чистая, в app/services/crm_link.py.
"""
from __future__ import annotations

from fastapi import APIRouter, Depends, File, Form, Request, UploadFile
from sqlalchemy.exc import IntegrityError
from sqlalchemy.orm import Session
from starlette.concurrency import run_in_threadpool

from app.api import routes_catalog as catalog
from app.core.config import get_settings
from app.core.errors import ApiError, from_catalog_error
from app.core.memory_upload import read_frame
from app.core.schemas import ProductIn
from app.db.models import PRODUCT_ACTIVE, PRODUCT_ARCHIVED, Product
from app.db.session import get_db
from app.services import crm_link
from app.services.barcode import normalize_code
from app.services.catalog_upload import (
    DEFAULT_BRAND,
    DEFAULT_CATEGORY,
    MAX_TEXT_LEN,
    CatalogAddError,
    InputError,
    clean_name,
    clean_text,
    find_duplicate,
    parse_price,
    save_photos,
)

router = APIRouter(prefix="/api/v1/integration/crm", tags=["integration"])


def require_crm_token(request: Request) -> None:
    """Пропускает только запросы CRM с верным секретом. Связка не настроена — 503 (выключена), а не открытый доступ."""
    expected = getattr(get_settings(), "crm_integration_token", "")
    if crm_link.token_state(expected) != "on":
        raise ApiError(503, "crm_integration_off",
                       "Связка с CRM выключена: задайте CRM_INTEGRATION_TOKEN (не короче 16 символов) в .env обеих программ.")
    if not crm_link.token_ok(expected, request.headers.get(crm_link.TOKEN_HEADER)):
        raise ApiError(401, "crm_token_invalid", "Неверный секрет связки с CRM (X-Integration-Token).")


def _link_error(exc: crm_link.CrmLinkError) -> ApiError:
    return ApiError(422, exc.code, exc.message)


@router.get("/status")
def crm_status(db: Session = Depends(get_db), _ok: None = Depends(require_crm_token)) -> dict:
    """Проверка связки из настроек CRM: секрет верный, база доступна; сколько товаров CRM уже здесь."""
    total = db.query(Product.id).filter(Product.sku.like(f"{crm_link.CRM_SKU_PREFIX}%")).count()
    return {"ok": True, "crm_products": total}


def _barcode_for(db: Session, raw: str, product_id: str | None) -> tuple[str | None, list[str]]:
    """Штрихкод из CRM -> (код для привязки или None, предупреждения). Код CRM, который не похож на EAN/UPC (например,
    бирка «A-102»), здесь не нужен: распознавание по штрихкоду работает с EAN/UPC, а товар всё равно узнаётся по фото."""
    text = (raw or "").strip()
    if not text:
        return None, []
    code = normalize_code(text)
    if code is None:
        return None, [f"Штрихкод {text} не EAN/UPC — не привязан; товар узнаётся по фото."]
    owner = catalog._owners(db, [code]).get(code)
    if owner and owner[0] != product_id:
        return None, [f"Штрихкод {code} уже привязан к товару «{owner[1]}» — к этому не привязан."]
    if owner:
        return None, []                          # уже привязан к этому же товару
    return code, []


def _create(db: Session, sku: str, name: str, price: float | None, category: str, barcode: str,
            photo: UploadFile | None) -> dict:
    if photo is None or not (photo.filename or "").strip():
        # Без фото товар нечем узнавать: «Узнать товар» не заводит товары без фото. CRM пришлёт его, когда фото появится.
        return {"status": "skipped", "reason": "photo_required", "sku": sku}
    others = db.query(Product.id, Product.name).all()
    duplicate = find_duplicate(name, [(r.id, r.name) for r in others])
    if duplicate:
        raise catalog._duplicate_error(duplicate)
    code, warnings = _barcode_for(db, barcode, None)
    photos, photo_notes = catalog._normalize_uploads([photo])
    try:
        saved = save_photos(catalog._photos_dir(), sku, photos)
    except CatalogAddError as exc:
        raise from_catalog_error(422, exc) from exc
    product_in = ProductIn(sku=sku, name=name, brand=DEFAULT_BRAND, category=category, expected_price=price,
                           reference_image_urls=saved.refs, barcodes=[code] if code else [])
    task_id = catalog._enqueue(lambda: catalog.add_catalog_product_task.delay(product_in.model_dump()))
    return {"status": "queued", "sku": sku, "task_id": task_id,
            "warnings": warnings + [n["message"] for n in photo_notes]}


def _update(db: Session, product: Product, name: str, price: float | None, category: str, barcode: str,
            active: bool | None, photo: UploadFile | None, photo_changed: bool) -> dict:
    if name != product.name:
        others = db.query(Product.id, Product.name).filter(Product.id != product.id).all()
        duplicate = find_duplicate(name, [(r.id, r.name) for r in others])
        if duplicate:
            raise catalog._duplicate_error(duplicate)
    changes: dict[str, object] = {"name": name, "category": category, "expected_price": price}
    if product.price_is_demo:
        changes["price_is_demo"] = False
    if active is not None:
        status = PRODUCT_ACTIVE if active else PRODUCT_ARCHIVED
        if (product.status or PRODUCT_ACTIVE) != status:
            from app.services import audit            # здесь, а не в начале файла: журнал тянет SQLAlchemy-запросы
            audit.record(db, "catalog.product.archived" if status == PRODUCT_ARCHIVED else "catalog.product.restored",
                         actor=audit.AuditActor(None, "crm"), target_type="product", target_id=product.id,
                         before={"status": product.status or PRODUCT_ACTIVE}, after={"status": status},
                         reason="Изменено в CRM")
            changes["status"] = status
    code, warnings = _barcode_for(db, barcode, product.id)
    before_version = product.version or 1
    catalog._apply_product_changes(db, product, changes, None, code)
    try:
        db.commit()
    except IntegrityError:
        db.rollback()
        raise catalog._concurrent_update_error() from None
    result: dict = {"status": "updated" if (product.version or 1) != before_version else "unchanged", "sku": product.sku,
                    "product_id": product.id, "warnings": warnings}
    if photo_changed and photo is not None and (photo.filename or "").strip():
        photos, notes = catalog._normalize_uploads([photo])
        try:
            saved = save_photos(catalog._photos_dir(), product.sku, photos)
        except CatalogAddError as exc:
            raise from_catalog_error(422, exc) from exc
        result["task_id"] = catalog._enqueue(lambda: catalog.add_catalog_photos_task.delay(product.id, saved.refs))
        result["warnings"] += [n["message"] for n in notes]
    return result


@router.post("/products")
def sync_product(
    crm_id: str = Form(...),
    name: str = Form(""),
    price: str = Form(""),
    category: str = Form(""),
    barcode: str = Form(""),
    active: str = Form(""),
    photo_changed: str = Form(""),
    photo: UploadFile | None = File(None),
    db: Session = Depends(get_db),
    _ok: None = Depends(require_crm_token),
) -> dict:
    """Товар CRM -> каталог «Узнать товар». Нет такого — создаётся (нужно фото; без фото — status=skipped). Есть — обновляются
    название, цена, категория, штрихкод, «продаётся / снят с продажи» (архив). Новое фото добавляется к товару, только если
    photo_changed=1: повторная полная выгрузка не плодит одинаковые фото."""
    try:
        sku = crm_link.crm_sku(crm_id)
        is_active = crm_link.parse_active(active)
        clean = clean_name(name)
        price_value = parse_price(price)
        category_value = clean_text(category, label="категорию", max_len=MAX_TEXT_LEN, default=DEFAULT_CATEGORY)
    except crm_link.CrmLinkError as exc:
        raise _link_error(exc) from exc
    except InputError as exc:
        raise from_catalog_error(422, exc) from exc
    product = db.query(Product).filter(Product.sku == sku).one_or_none()
    if product is None:
        if is_active is False:
            return {"status": "skipped", "reason": "inactive", "sku": sku}   # снятый с продажи товар заводить незачем
        return _create(db, sku, clean, price_value, category_value, barcode, photo)
    return _update(db, product, clean, price_value, category_value, barcode, is_active, photo,
                   crm_link.parse_active(photo_changed) is True)


@router.post("/identify")
async def crm_identify(
    request: Request,
    lang: str | None = None,
    db: Session = Depends(get_db),
    _ok: None = Depends(require_crm_token),
) -> dict:
    """Кадр с кассы CRM (поле file формы или тело image/*) -> {status, product: {crm_id, name, score}, candidates, by}.
    Распознавание то же, что у сотрудника на странице «Узнать товар» (штрихкод на кадре — раньше вида), но без обучения
    от продавца: на кассе выбор кандидата делает CRM."""
    data = await read_frame(request, catalog.IDENTIFY_MAX_MB * 1024 * 1024)
    from app.services.product_namer import normalize_lang     # noqa: PLC0415
    with catalog.model_gate.identify_turn():
        result = await run_in_threadpool(catalog.run_identify, db, data, normalize_lang(lang))
    ids = [str(p.get("id")) for p in [result.get("product"), *(result.get("candidates") or [])] if p and p.get("id")]
    rows = db.query(Product.id, Product.sku).filter(Product.id.in_(ids)).all() if ids else []
    return crm_link.map_identify(result, {r.id: r.sku for r in rows})
