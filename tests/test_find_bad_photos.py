"""Плохие фото в эталонах (scripts/find_bad_photos.py): что считается плохим, сколько фото остаётся, план уборки."""
import pytest

from scripts.find_bad_photos import is_bad, is_good_front, photos_left, plan, why_of
from tests.test_product_images import database, env  # noqa: F401 — фикстуры с настоящей базой


def row(**kw) -> dict:
    base = {"image_id": "1", "sku": "A", "side": "front", "opened": "нет", "no_product": "нет", "left": 0}
    base.update(kw)
    return base


def test_bad_is_back_opened_or_no_product():
    assert not is_bad(row())
    assert not is_bad(row(side="other"))              # «сбоку/непонятно» не трогаем
    assert is_bad(row(side="back"))
    assert is_bad(row(opened="да"))
    assert is_bad(row(no_product="да"))


def test_why_names_every_reason():
    assert why_of(row(side="back")) == "обратная сторона"
    assert why_of(row(opened="да")) == "вскрытый товар"
    assert why_of(row(side="back", opened="да", no_product="да")) == "нет товара в кадре, вскрытый товар, обратная сторона"
    assert why_of(row()) == "лицевая сторона"


def test_photos_left_counts_good_photos_of_same_product():
    rows = [row(sku="A", side="back"), row(sku="A"), row(sku="A"), row(sku="B", opened="да")]
    photos_left(rows)
    assert [r["left"] for r in rows] == [2, 2, 2, 0]


def test_plan_takes_only_delete_and_deactivate():
    rows = [{"image_id": "1", "decision": "delete"}, {"image_id": "2", "decision": "keep"},
            {"image_id": "3", "decision": " Deactivate "}, {"image_id": "4", "decision": ""}]
    images = {"1": ("p", True), "2": ("p", True), "3": ("p", True)}
    counts = {"p": 5}
    assert [(r["image_id"], o) for r, o in plan(rows, images, counts)] == [("1", "delete"), ("3", "deactivate")]


def test_plan_skips_unknown_photo():
    rows = [{"image_id": "9", "decision": "delete"}]
    assert plan(rows, {}, {})[0][1] == "skip:нет такого фото"


def test_plan_never_leaves_product_without_photos():
    """Железное правило: последнее фото товара не трогаем — иначе товар не узнать по виду совсем."""
    rows = [{"image_id": "1", "decision": "delete"}, {"image_id": "2", "decision": "delete"}]
    images = {"1": ("p", True), "2": ("p", True)}
    assert [o for _r, o in plan(rows, images, {"p": 2})] == ["delete", "skip:последнее фото товара"]


def test_plan_already_deactivated_is_same():
    rows = [{"image_id": "1", "decision": "deactivate"}]
    assert plan(rows, {"1": ("p", False)}, {"p": 3})[0][1] == "same"


@pytest.mark.parametrize("decision", ["delete", "deactivate"])
def test_plan_counts_each_product_separately(decision):
    rows = [{"image_id": "1", "decision": decision}, {"image_id": "2", "decision": decision}]
    images = {"1": ("p", True), "2": ("q", True)}
    assert [o for _r, o in plan(rows, images, {"p": 2, "q": 1})] == [decision, "skip:последнее фото товара"]


# ------------------------------------------------------------------ пересборка индекса после удаления

def test_rebuild_index_has_no_backfill_flag():
    """После удаления фото пересборка не должна возвращать их в базу из прежнего индекса."""
    from pathlib import Path
    text = Path("scripts/rebuild_index.py").read_text(encoding="utf-8")
    assert '"--no-backfill"' in text
    assert "index=None if args.no_backfill else current" in text


def test_apply_tells_how_to_rebuild_the_index():
    from pathlib import Path
    text = Path("scripts/find_bad_photos.py").read_text(encoding="utf-8")
    assert "scripts.rebuild_index --apply --no-backfill --allow-missing" in text


def test_backfill_without_index_does_not_bring_deleted_photos_back(env):  # noqa: F811 — фикстура из test_product_images
    """Железо под --no-backfill: с index=None запись об удалённом фото из прежнего индекса не восстанавливается."""
    import numpy as np

    from app.db.models import ProductImage
    from app.pipeline import matcher as M
    from app.services import product_images as P
    from app.services.catalog_upload import folder_name, list_photo_files, upload_ref
    from tests.test_product_images import SIG

    env.add_product("p1", "KOLA")
    index = M.open_catalog_index(env.path, 3, SIG)
    index.add("p1", np.array([[1.0, 0, 0]], dtype=np.float32), ["import:" + "c" * 64])
    index.save(env.path)
    index = M.open_catalog_index(env.path, 3)
    kw = {"folder_of": folder_name, "list_photos": list_photo_files, "upload_ref": upload_ref}
    assert P.backfill(env.registry, env.products(), env.uploads, index=None, **kw).import_registered == 0
    assert env.db.query(ProductImage).count() == 0
    assert P.backfill(env.registry, env.products(), env.uploads, index=index, **kw).import_registered == 1


def test_good_front_is_only_front_whole_product_in_frame():
    good = {"side": "front", "opened": "нет", "no_product": "нет"}
    assert is_good_front(good)
    assert not is_good_front({**good, "side": "back"})
    assert not is_good_front({**good, "side": "other"})     # «сбоку/непонятно» в эталоны не берём
    assert not is_good_front({**good, "opened": "да"})
    assert not is_good_front({**good, "no_product": "да"})
