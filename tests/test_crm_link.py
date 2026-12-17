"""Связка с CRM: соответствие товаров, секрет, ответ для кассы (app/services/crm_link.py) — чистая логика, без базы."""
from __future__ import annotations

import pytest

from app.services import crm_link
from app.services.crm_link import CrmLinkError, crm_id_of, crm_sku, map_identify, parse_active, token_ok, token_state

SECRET = "s3cret-s3cret-s3cret"


def test_sku_roundtrip():
    assert crm_sku(42) == "crm-42"
    assert crm_sku(" 7 ") == "crm-7"
    assert crm_id_of("crm-42") == 42


@pytest.mark.parametrize("bad", ["0", "-3", "abc", "", "1.5", "99999999999"])
def test_sku_rejects_bad_ids(bad):
    with pytest.raises(CrmLinkError):
        crm_sku(bad)


@pytest.mark.parametrize("sku", ["cola-05", "crm-", "crm-0", "crm-07", "CRM-5", "crm-5x", None, ""])
def test_foreign_skus_are_not_crm(sku):
    assert crm_id_of(sku) is None


def test_token_disabled_when_missing_or_short():
    assert token_state("") == "off"
    assert token_state("short") == "off"
    assert token_state(SECRET) == "on"
    assert not token_ok("", "")
    assert not token_ok("short", "short")          # короткий секрет не включает связку даже при совпадении


def test_token_must_match():
    assert token_ok(SECRET, SECRET)
    assert not token_ok(SECRET, SECRET + "x")
    assert not token_ok(SECRET, None)


def test_parse_active():
    assert parse_active("1") is True and parse_active("0") is False and parse_active("") is None
    with pytest.raises(CrmLinkError):
        parse_active("maybe")


SKUS = {"u1": "crm-10", "u2": "crm-11", "u3": "cola-manual"}


def product(pid, name="Товар", score=0.9):
    return {"id": pid, "name": name, "brand": "", "expected_price": None, "score": score}


def test_matched_crm_product():
    out = map_identify({"status": "matched", "product": product("u1", "Платье"), "candidates": [product("u1")], "by": "view"}, SKUS)
    assert out["status"] == "matched"
    assert out["product"] == {"crm_id": 10, "name": "Платье", "score": 0.9}
    assert out["by"] == "view"


def test_matched_manual_product_is_not_sold_as_crm():
    """Уверенно узнан товар, заведённый вручную в «Узнать товар»: в CRM его нет — касса не должна его получить."""
    out = map_identify({"status": "matched", "product": product("u3"), "candidates": [product("u3")]}, SKUS)
    assert out["status"] == "unknown" and out["product"] is None and out["candidates"] == []


def test_matched_manual_but_crm_candidates_become_choice():
    out = map_identify({"status": "matched", "product": product("u3"), "candidates": [product("u3"), product("u2", score=0.5)]}, SKUS)
    assert out["status"] == "uncertain"
    assert [c["crm_id"] for c in out["candidates"]] == [11]


def test_uncertain_keeps_best_first_and_dedups():
    result = {"status": "uncertain", "product": product("u2", score=0.7),
              "candidates": [product("u1", score=0.69), product("u2", score=0.7), product("u3", score=0.6)]}
    out = map_identify(result, SKUS)
    assert out["status"] == "uncertain" and out["product"] is None
    assert [c["crm_id"] for c in out["candidates"]] == [11, 10]


def test_unknown_and_empty_catalog():
    assert map_identify({"status": "unknown", "product": None, "candidates": []}, SKUS)["status"] == "unknown"
    assert map_identify({"status": "empty_catalog", "product": None, "candidates": []}, {})["status"] == "empty_catalog"


def test_candidates_capped():
    many = {f"x{i}": f"crm-{i + 1}" for i in range(9)}
    out = map_identify({"status": "uncertain", "product": None, "candidates": [product(k) for k in many]}, many)
    assert len(out["candidates"]) == 5


def test_header_name_is_stable():
    """CRM (crm/app/Services/Uznat.php) шлёт ровно этот заголовок."""
    assert crm_link.TOKEN_HEADER == "X-Integration-Token"


def test_menu_url_only_http_without_trailing_slash():
    assert crm_link.menu_url(" http://localhost:8080/ ") == "http://localhost:8080"
    assert crm_link.menu_url("https://crm.example.uz") == "https://crm.example.uz"
    for bad in (None, "", "javascript:alert(1)", "localhost:8080", "http://a b", 'http://x"y', "ftp://x"):
        assert crm_link.menu_url(bad) is None, bad
