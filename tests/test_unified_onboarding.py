"""Тесты единой пошаговой регистрации (onboarding) и бесшовного перехода в CRM (SSO)."""
from __future__ import annotations

from unittest.mock import patch

import pytest
from fastapi import FastAPI
from fastapi.testclient import TestClient
from sqlalchemy import create_engine
from sqlalchemy.orm import sessionmaker
from sqlalchemy.pool import StaticPool

from app.api.routes_auth import login_throttle, router as auth_router
from app.core.error_handlers import install_error_handlers
from app.core.security import Role
from app.db.models import Base, Store
from app.db.session import get_db
from app.services.auth_service import AuthService

LOCAL = {"Host": "localhost:8000"}


@pytest.fixture
def env():
    login_throttle._attempts.clear() if hasattr(login_throttle, "_attempts") else None
    engine = create_engine("sqlite://", connect_args={"check_same_thread": False}, poolclass=StaticPool)
    Base.metadata.create_all(engine)
    Session = sessionmaker(bind=engine, autoflush=False, autocommit=False)

    test_app = FastAPI()
    install_error_handlers(test_app)
    test_app.include_router(auth_router)

    def _override_db():
        db = Session()
        try:
            yield db
        finally:
            db.close()

    test_app.dependency_overrides[get_db] = _override_db
    client = TestClient(test_app, base_url="http://localhost:8000")

    def make_owner_link():
        with Session() as db:
            svc = AuthService(db)
            user = svc.create_user("initial_owner", "TempPass123!", Role.ADMIN)
            svc.set_owner(user.id)
            token, _ = svc.create_setup_link(user)
            return user.id, token

    with patch("app.api.routes_auth._this_computer", return_value=True):
        yield client, Session, make_owner_link


def test_setup_check_detects_onboarding(env):
    client, _, make_owner_link = env
    _, token = make_owner_link()

    with patch("app.services.crm_client.crm_enabled", return_value=True), \
         patch("app.services.crm_client.get_setup_status", return_value={"enabled": True, "reachable": True, "setup_needed": True}):
        r = client.post("/api/v1/auth/setup/check", json={"token": token}, headers=LOCAL)
    assert r.status_code == 200
    body = r.json()
    assert body["valid"] is True
    assert body["mode"] == "onboarding"
    assert body["crm_enabled"] is True
    assert body["crm_setup_needed"] is True


def test_unified_onboarding_skips_optional_and_syncs_crm(env):
    client, Session, make_owner_link = env
    _, token = make_owner_link()

    called = {}

    def fake_provision(**kwargs):
        called.update(kwargs)
        return {"ok": True, "status": 201, "code": "ok", "message": ""}

    with patch("app.services.crm_client.crm_enabled", return_value=True), \
         patch("app.services.crm_client.provision_setup", side_effect=fake_provision):
        r = client.post(
            "/api/v1/auth/onboarding",
            data={
                "token": token,
                "shop_name": "Мой Супермаркет",
                "full_name": "Азиз Каримов",
                "username": "aziz_owner",
                "password": "StrongPassword99!",
            },
            headers=LOCAL,
        )

    assert r.status_code == 200, r.text
    body = r.json()
    assert body["access_token"]
    assert body["username"] == "aziz_owner"
    assert body["crm_synced"] is True
    assert called["shop_name"] == "Мой Супермаркет"
    assert called["full_name"] == "Азиз Каримов"
    assert called["username"] == "aziz_owner"
    assert called["shop_phone"] == ""

    with Session() as db:
        store = db.query(Store).filter(Store.name == "Мой Супермаркет").first()
        assert store is not None

    # Повторное использование той же одноразовой ссылки запрещено
    r2 = client.post(
        "/api/v1/auth/onboarding",
        data={
            "token": token,
            "shop_name": "Другой",
            "full_name": "Имя",
            "username": "other_owner",
            "password": "StrongPassword99!",
        },
        headers=LOCAL,
    )
    assert r2.status_code == 401


def test_crm_sso_returns_ticket_url_and_fallback(env):
    client, _, make_owner_link = env
    _, token = make_owner_link()
    with patch("app.services.crm_client.crm_enabled", return_value=False):
        r = client.post(
            "/api/v1/auth/onboarding",
            data={
                "token": token,
                "shop_name": "Магазин SSO",
                "full_name": "Владелец",
                "username": "sso_owner",
                "password": "StrongPassword99!",
                "pin": "482913",
            },
            headers=LOCAL,
        )
    assert r.status_code == 200, r.text
    access = r.json()["access_token"]
    auth_h = {"Authorization": f"Bearer {access}"}

    with patch("app.services.crm_client.crm_public_url", return_value="http://localhost:8080"), \
         patch("app.services.crm_client.request_sso_ticket", return_value={"ok": True, "ticket": "a" * 64, "code": "ok"}):
        res = client.post("/api/v1/auth/crm-sso", headers=auth_h)
    assert res.status_code == 200
    assert res.json() == {"url": "http://localhost:8080/auth/sso?ticket=" + "a" * 64, "sso": True}

    with patch("app.services.crm_client.crm_public_url", return_value="http://localhost:8080"), \
         patch("app.services.crm_client.request_sso_ticket", return_value={"ok": False, "ticket": None, "code": "unreachable"}):
        res2 = client.post("/api/v1/auth/crm-sso", headers=auth_h)
    assert res2.status_code == 200
    assert res2.json()["url"] == "http://localhost:8080/"
    assert res2.json()["sso"] is False


def test_direct_startup_onboarding_without_token_and_pin_skip(env):
    client, Session, make_owner_link = env
    make_owner_link()

    with patch("app.services.crm_client.crm_enabled", return_value=True), \
         patch("app.services.crm_client.get_setup_status", return_value={"enabled": True, "reachable": True, "setup_needed": True}):
        info = client.get("/api/v1/auth/local", headers=LOCAL).json()
    assert info["this_computer"] is True
    assert info["onboarding_needed"] is True
    assert info["crm_enabled"] is True
    assert info["crm_setup_needed"] is True
    assert info["default_username"] == "initial_owner"

    # Прямая регистрация при старте (без #setup= токена) и с пропуском ПИН-кода
    with patch("app.services.crm_client.crm_enabled", return_value=True), \
         patch("app.services.crm_client.get_setup_status", return_value={"enabled": True, "reachable": True, "setup_needed": True}), \
         patch("app.services.crm_client.provision_setup", return_value={"ok": True, "status": 201, "code": "ok", "message": ""}):
        r = client.post(
            "/api/v1/auth/onboarding",
            data={
                "shop_name": "Стартовый Магазин",
                "full_name": "Дильшод",
                "username": "dilshod",
                "password": "StrongPassword99!",
            },
            headers=LOCAL,
        )
    assert r.status_code == 200, r.text
    assert r.json()["access_token"]
    assert r.json()["crm_synced"] is True

    # После завершения (даже без ПИН) повторный запуск больше не требует регистрации
    with patch("app.services.crm_client.crm_enabled", return_value=True), \
         patch("app.services.crm_client.get_setup_status", return_value={"enabled": True, "reachable": True, "setup_needed": False}):
        after = client.get("/api/v1/auth/local", headers=LOCAL).json()
        assert after["onboarding_needed"] is False
        again = client.post(
            "/api/v1/auth/onboarding",
            data={
                "shop_name": "Чужой",
                "full_name": "Кто-то",
                "username": "hacker",
                "password": "StrongPassword99!",
            },
            headers=LOCAL,
        )
        assert again.status_code == 403
        assert again.json()["code"] == "onboarding_already_completed"

    # Даже если у владельца уже был ПИН, но CRM пуста — при старте показывается единая регистрация
    with Session() as db:
        svc = AuthService(db)
        owner = svc.setup_link_target(None)
        svc.set_own_pin(owner.id, "482917", None)
    with patch("app.services.crm_client.crm_enabled", return_value=True), \
         patch("app.services.crm_client.get_setup_status", return_value={"enabled": True, "reachable": True, "setup_needed": True}):
        crm_empty = client.get("/api/v1/auth/local", headers=LOCAL).json()
        assert crm_empty["onboarding_needed"] is True
        assert crm_empty["crm_setup_needed"] is True
