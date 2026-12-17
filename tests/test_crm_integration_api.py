"""API связки с CRM (app/api/routes_integration.py): секрет, выгрузка товаров, распознавание для кассы. SQLite в памяти,
очередь задач и модель — подмены, как в tests/test_catalog_upload_api.py."""
from __future__ import annotations

import importlib
import io
import sys
import types

import pytest

pytest.importorskip("fastapi")
pytest.importorskip("sqlalchemy")
pytest.importorskip("httpx")

import numpy as np  # noqa: E402
from fastapi import FastAPI  # noqa: E402
from fastapi.testclient import TestClient  # noqa: E402
from PIL import Image  # noqa: E402
from sqlalchemy import create_engine  # noqa: E402
from sqlalchemy.orm import sessionmaker  # noqa: E402
from sqlalchemy.pool import StaticPool  # noqa: E402

from app.core.error_handlers import install_error_handlers  # noqa: E402
from app.db.models import PRODUCT_ARCHIVED, Base, Product, ProductBarcodeORM  # noqa: E402
from app.db.session import get_db  # noqa: E402

SECRET = "crm-secret-0123456789"
H = {"X-Integration-Token": SECRET}


def jpeg(seed=1, w=400, h=300) -> bytes:
    rng = np.random.default_rng(seed)
    buf = io.BytesIO()
    Image.fromarray(rng.integers(0, 255, (h, w, 3), dtype=np.uint8)).save(buf, "JPEG")
    return buf.getvalue()


class FakeAsync:
    def __init__(self, ident, result=None):
        self.id, self.result, self.status = ident, result, "SUCCESS"

    def ready(self):
        return True

    def get(self, timeout=None, propagate=True, disable_sync_subtasks=True):
        return self.result


class Env:
    pass


@pytest.fixture
def env(tmp_path, monkeypatch):
    e = Env()
    e.queued = []
    e.identify_answer = {"status": "unknown", "product": None, "score": 0.0, "candidates": [], "demo_mode": False}
    e.token = SECRET

    def make_task(name, result=None):
        def delay(*args):
            e.queued.append((name, args))
            return FakeAsync(f"{name}-{len(e.queued)}", result() if callable(result) else result)

        def apply_async(args=(), kwargs=None, **options):
            return delay(*args)
        return types.SimpleNamespace(delay=delay, apply_async=apply_async)

    fake_worker = types.ModuleType("app.worker")
    fake_worker.add_catalog_product_task = make_task("add_product")
    fake_worker.add_catalog_photos_task = make_task("add_photos")
    fake_worker.identify_product_task = make_task("identify", result=lambda: e.identify_answer)
    fake_worker.recover_index_task = make_task("recover_index")
    fake_worker.learn_from_seller_task = make_task("learn")
    fake_worker.celery_app = types.SimpleNamespace(AsyncResult=lambda task_id: FakeAsync(task_id))
    monkeypatch.setitem(sys.modules, "app.worker", fake_worker)
    sys.modules.pop("app.api.routes_catalog", None)
    sys.modules.pop("app.api.routes_integration", None)
    routes_catalog = importlib.import_module("app.api.routes_catalog")
    routes_integration = importlib.import_module("app.api.routes_integration")
    monkeypatch.setattr(routes_catalog, "get_settings",
                        lambda: types.SimpleNamespace(max_upload_mb=1, media_root=str(tmp_path / "media")))
    monkeypatch.setattr(routes_integration, "get_settings", lambda: types.SimpleNamespace(crm_integration_token=e.token))

    engine = create_engine("sqlite://", connect_args={"check_same_thread": False}, poolclass=StaticPool)
    Base.metadata.create_all(engine)
    Session = sessionmaker(bind=engine, autoflush=False, autocommit=False)

    def override_get_db():
        db = Session()
        try:
            yield db
        finally:
            db.close()

    app = FastAPI()
    install_error_handlers(app)
    app.include_router(routes_integration.router)
    app.dependency_overrides[get_db] = override_get_db
    e.client, e.Session = TestClient(app, base_url="http://localhost"), Session
    yield e
    sys.modules.pop("app.api.routes_catalog", None)
    sys.modules.pop("app.api.routes_integration", None)
    sys.modules.pop("app.worker", None)


def sync(e, photo: bytes | None = None, headers=H, **fields):
    data = {"crm_id": "5", "name": "Платье летнее", "price": "250000.00", "category": "Платья", **fields}
    files = {"photo": ("p.jpg", photo, "image/jpeg")} if photo is not None else None
    return e.client.post("/api/v1/integration/crm/products", data=data, files=files, headers=headers)


def add(e, sku, name, status="active"):
    with e.Session() as db:
        p = Product(sku=sku, name=name, brand="—", category="Платья", status=status)
        db.add(p)
        db.commit()
        return p.id


# ------------------------------------------------------------------ секрет

def test_disabled_without_secret(env):
    env.token = ""
    resp = env.client.get("/api/v1/integration/crm/status", headers=H)
    assert resp.status_code == 503 and resp.json()["code"] == "crm_integration_off"


def test_wrong_or_missing_token(env):
    assert env.client.get("/api/v1/integration/crm/status").status_code == 401
    assert env.client.get("/api/v1/integration/crm/status", headers={"X-Integration-Token": "nope"}).status_code == 401
    assert sync(env, jpeg(), headers={}).status_code == 401
    assert env.queued == []


def test_status_counts_crm_products(env):
    add(env, "crm-1", "А")
    add(env, "manual", "Б")
    resp = env.client.get("/api/v1/integration/crm/status", headers=H)
    assert resp.status_code == 200 and resp.json() == {"ok": True, "crm_products": 1}


# ------------------------------------------------------------------ выгрузка товаров

def test_create_queues_product_with_crm_sku(env):
    resp = sync(env, jpeg(), barcode="4600000000008")
    assert resp.status_code == 200, resp.text
    body = resp.json()
    assert body["status"] == "queued" and body["sku"] == "crm-5"
    name, (payload,) = env.queued[0]
    assert name == "add_product"
    assert payload["sku"] == "crm-5" and payload["name"] == "Платье летнее" and payload["expected_price"] == 250000.0
    assert payload["category"] == "Платья" and payload["barcodes"] == ["4600000000008"]
    assert len(payload["reference_image_urls"]) == 1


def test_create_without_photo_is_skipped(env):
    resp = sync(env)
    assert resp.status_code == 200 and resp.json()["status"] == "skipped" and resp.json()["reason"] == "photo_required"
    assert env.queued == []


def test_inactive_new_product_is_skipped(env):
    resp = sync(env, jpeg(), active="0")
    assert resp.json()["status"] == "skipped" and env.queued == []


def test_non_ean_barcode_is_ignored_with_warning(env):
    resp = sync(env, jpeg(), barcode="A-102")
    assert resp.status_code == 200
    assert env.queued[0][1][0]["barcodes"] == []
    assert any("A-102" in w for w in resp.json()["warnings"])


def test_duplicate_name_of_manual_product_conflicts(env):
    add(env, "manual-1", "Платье летнее")
    resp = sync(env, jpeg())
    assert resp.status_code == 409 and resp.json()["code"] == "product_duplicate"
    assert env.queued == []


def test_update_existing_changes_fields_and_archives(env):
    pid = add(env, "crm-5", "Старое название")
    resp = sync(env, jpeg(), name="Новое название", price="99000", active="0")
    assert resp.status_code == 200, resp.text
    assert resp.json()["status"] == "updated"
    assert env.queued == []                       # фото без photo_changed=1 не добавляется повторно
    with env.Session() as db:
        p = db.get(Product, pid)
        assert p.name == "Новое название" and p.expected_price == 99000.0 and p.status == PRODUCT_ARCHIVED
        assert p.version == 2


def test_update_unchanged_does_not_bump_version(env):
    pid = add(env, "crm-5", "Платье летнее")
    sync(env, name="Платье летнее")
    resp = sync(env, name="Платье летнее")
    assert resp.json()["status"] == "unchanged"
    with env.Session() as db:
        assert db.get(Product, pid).version == 2      # первый вызов поставил цену и категорию, второй — ничего


def test_update_with_new_photo(env):
    pid = add(env, "crm-5", "Платье летнее")
    resp = sync(env, jpeg(2), photo_changed="1")
    assert resp.status_code == 200
    assert env.queued and env.queued[0][0] == "add_photos" and env.queued[0][1][0] == pid


def test_update_attaches_barcode_unless_taken(env):
    pid = add(env, "crm-5", "Платье летнее")
    other = add(env, "manual-9", "Кофта")
    with env.Session() as db:
        db.add(ProductBarcodeORM(barcode="4600000000008", product_id=other))
        db.commit()
    resp = sync(env, barcode="4600000000008")
    assert resp.status_code == 200 and resp.json()["warnings"]
    resp = sync(env, barcode="5000112637922")
    assert resp.status_code == 200
    with env.Session() as db:
        assert db.get(ProductBarcodeORM, "5000112637922").product_id == pid


def test_bad_crm_id(env):
    resp = sync(env, jpeg(), crm_id="abc")
    assert resp.status_code == 422 and resp.json()["code"] == "crm_id_invalid"


# ------------------------------------------------------------------ распознавание для кассы

def test_identify_maps_to_crm_id(env):
    pid = add(env, "crm-5", "Платье летнее")
    env.identify_answer = {"status": "matched", "product": {"id": pid, "name": "Платье летнее", "brand": "", "expected_price": None,
                                                            "score": 0.91}, "score": 0.91, "candidates": [], "demo_mode": False}
    resp = env.client.post("/api/v1/integration/crm/identify", files={"file": ("f.jpg", jpeg(), "image/jpeg")}, headers=H)
    assert resp.status_code == 200, resp.text
    body = resp.json()
    assert body["status"] == "matched" and body["product"]["crm_id"] == 5


def test_identify_hides_manual_products(env):
    pid = add(env, "manual-1", "Кола")
    env.identify_answer = {"status": "matched", "product": {"id": pid, "name": "Кола", "brand": "", "expected_price": None,
                                                            "score": 0.95}, "score": 0.95, "candidates": [], "demo_mode": False}
    resp = env.client.post("/api/v1/integration/crm/identify", files={"file": ("f.jpg", jpeg(), "image/jpeg")}, headers=H)
    assert resp.status_code == 200 and resp.json()["status"] == "unknown"


def test_identify_requires_token(env):
    resp = env.client.post("/api/v1/integration/crm/identify", files={"file": ("f.jpg", jpeg(), "image/jpeg")})
    assert resp.status_code == 401
