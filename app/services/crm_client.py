"""
Серверный клиент «Узнать товар» → CRM (объединённый режим):
  - проверка, нужна ли первичная регистрация CRM (GET /api/uznat/setup-status);
  - единая регистрация владельца и магазина в CRM (POST /api/uznat/setup);
  - запрос одноразового билета бесшовного входа в CRM (POST /api/uznat/sso-ticket).

Аутентификация — общий секрет CRM_INTEGRATION_TOKEN в заголовке X-Integration-Token.
Только стандартная библиотека Python (urllib.request), без лишних зависимостей.
"""
from __future__ import annotations

import json
import secrets
import urllib.error
import urllib.request
from typing import Any

from app.core.config import get_settings
from app.services import crm_link


def crm_public_url() -> str | None:
    """Адрес CRM для браузера пользователя (CRM_URL)."""
    return crm_link.menu_url(getattr(get_settings(), "crm_url", ""))


def crm_internal_url() -> str | None:
    """Адрес CRM для серверных запросов (CRM_INTERNAL_URL, иначе CRM_URL)."""
    settings = get_settings()
    internal = crm_link.menu_url(getattr(settings, "crm_internal_url", ""))
    return internal or crm_link.menu_url(getattr(settings, "crm_url", ""))


def crm_enabled() -> bool:
    """Связка с CRM настроена: задан адрес CRM и общий секрет (не короче 16 символов)."""
    token = getattr(get_settings(), "crm_integration_token", "")
    return crm_internal_url() is not None and crm_link.token_state(token) == "on"


def _multipart(fields: dict[str, str], files: dict[str, tuple[str, str, bytes]]) -> tuple[bytes, str]:
    boundary = "----uznat" + secrets.token_hex(12)
    chunks: list[bytes] = []
    for name, value in fields.items():
        safe = name.replace('"', "").replace("\r", "").replace("\n", "")
        chunks.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{safe}"\r\n\r\n'.encode("utf-8")
            + value.encode("utf-8")
            + b"\r\n"
        )
    for name, (filename, content_type, data) in files.items():
        safe_name = name.replace('"', "").replace("\r", "").replace("\n", "")
        safe_file = filename.replace('"', "").replace("\r", "").replace("\n", "")
        safe_type = content_type.replace("\r", "").replace("\n", "") or "application/octet-stream"
        chunks.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{safe_name}"; filename="{safe_file}"\r\n'
            f"Content-Type: {safe_type}\r\n\r\n".encode("utf-8")
            + data
            + b"\r\n"
        )
    chunks.append(f"--{boundary}--\r\n".encode("utf-8"))
    return b"".join(chunks), f"multipart/form-data; boundary={boundary}"


def _request(
    method: str,
    path: str,
    *,
    fields: dict[str, str] | None = None,
    files: dict[str, tuple[str, str, bytes]] | None = None,
    timeout: float = 5.0,
) -> tuple[int, dict[str, Any] | None, str | None]:
    base = crm_internal_url()
    token = (getattr(get_settings(), "crm_integration_token", "") or "").strip()
    if not base or crm_link.token_state(token) != "on":
        return 0, None, "disabled"

    headers = {
        crm_link.TOKEN_HEADER: token,
        "Accept": "application/json",
    }
    data: bytes | None = None
    if method.upper() == "POST":
        data, content_type = _multipart(fields or {}, files or {})
        headers["Content-Type"] = content_type

    req = urllib.request.Request(base + path, data=data, headers=headers, method=method.upper())
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            status = getattr(resp, "status", 200)
            raw = resp.read().decode("utf-8", errors="replace")
            parsed = json.loads(raw) if raw.strip() else {}
            return status, parsed if isinstance(parsed, dict) else None, None
    except urllib.error.HTTPError as exc:
        raw = ""
        try:
            raw = exc.read().decode("utf-8", errors="replace")
        except Exception:  # noqa: BLE001
            pass
        parsed = None
        try:
            val = json.loads(raw)
            if isinstance(val, dict):
                parsed = val
        except Exception:  # noqa: BLE001
            pass
        return exc.code, parsed, "http"
    except Exception:  # noqa: BLE001
        return 0, None, "unreachable"


def get_setup_status(timeout: float = 2.5) -> dict[str, Any]:
    """Узнать у CRM, пуста ли её база (нужна ли первичная регистрация)."""
    if not crm_enabled():
        return {"enabled": False, "reachable": False, "setup_needed": False}
    status, data, err = _request("GET", "/api/uznat/setup-status", timeout=timeout)
    if err is None and status == 200 and isinstance(data, dict):
        return {"enabled": True, "reachable": True, "setup_needed": bool(data.get("setup_needed"))}
    return {"enabled": True, "reachable": False, "setup_needed": False}


def provision_setup(
    *,
    shop_name: str,
    full_name: str,
    username: str,
    password: str,
    shop_phone: str = "",
    shop_address: str = "",
    currency_label: str = "",
    logo_bytes: bytes | None = None,
    logo_name: str | None = None,
    logo_type: str | None = None,
    timeout: float = 10.0,
) -> dict[str, Any]:
    """Создать магазин и владельца в пустой CRM (вызывается из единого мастера регистрации)."""
    if not crm_enabled():
        return {"ok": False, "status": 0, "code": "disabled", "message": ""}
    fields = {
        "shop_name": shop_name,
        "full_name": full_name,
        "username": username,
        "password": password,
        "shop_phone": shop_phone,
        "shop_address": shop_address,
        "currency_label": currency_label,
    }
    files: dict[str, tuple[str, str, bytes]] = {}
    if logo_bytes:
        files["shop_logo"] = (logo_name or "logo.png", logo_type or "image/png", logo_bytes)
    status, data, err = _request("POST", "/api/uznat/setup", fields=fields, files=files, timeout=timeout)
    if err is None and status in (200, 201) and isinstance(data, dict) and data.get("ok"):
        return {"ok": True, "status": status, "code": "ok", "message": ""}
    code = str((data or {}).get("code") or err or "error")
    message = str((data or {}).get("message") or "")
    return {"ok": False, "status": status, "code": code, "message": message}


def request_sso_ticket(*, username: str, is_owner: bool = False, timeout: float = 4.0) -> dict[str, Any]:
    """Запросить одноразовый 60-секундный билет для бесшовного входа сотрудника в CRM."""
    if not crm_enabled():
        return {"ok": False, "ticket": None, "code": "disabled"}
    status, data, err = _request(
        "POST",
        "/api/uznat/sso-ticket",
        fields={"username": username, "is_owner": "1" if is_owner else "0"},
        timeout=timeout,
    )
    if err is None and status == 200 and isinstance(data, dict) and data.get("ok") and data.get("ticket"):
        return {"ok": True, "ticket": str(data["ticket"]), "code": "ok"}
    code = str((data or {}).get("code") or err or "error")
    return {"ok": False, "ticket": None, "code": code}
