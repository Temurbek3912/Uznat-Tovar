"""Замер «до/после» уборки плохих фото (ml/benchmark_bad_photos.py): чтение списка и сборка каталога без них."""
import numpy as np

from ml.benchmark_bad_photos import catalog_after, read_bad
from ml.benchmark_seller_learning import Photo


def photo(image_id: str, product_id: str = "p") -> Photo:
    return Photo(image_id, product_id, np.zeros(4, dtype=np.float32))


def write(tmp_path, text: str):
    path = tmp_path / "bad.csv"
    path.write_text(text, encoding="utf-8")
    return path


def test_read_bad_without_decision_column_takes_every_row(tmp_path):
    bad, side = read_bad(write(tmp_path, "image_id,side\n1,back\n2,other\n"))
    assert bad == {"1", "2"}
    assert side == {"1": "back", "2": "other"}


def test_read_bad_with_decision_column_takes_only_removals(tmp_path):
    bad, _side = read_bad(write(tmp_path, "image_id,decision\n1,delete\n2,keep\n3, Deactivate \n4,\n"))
    assert bad == {"1", "3"}


def test_read_bad_skips_empty_image_id(tmp_path):
    bad, _side = read_bad(write(tmp_path, "image_id,decision\n,delete\n5,delete\n"))
    assert bad == {"5"}


def test_catalog_after_drops_bad_photos():
    base = {"p": [photo("1"), photo("2"), photo("3")], "q": [photo("4", "q")]}
    after, removed, kept_last = catalog_after(base, {"1", "3"})
    assert [p.image_id for p in after["p"]] == ["2"]
    assert [p.image_id for p in after["q"]] == ["4"]
    assert (removed, kept_last) == (2, 0)


def test_catalog_after_keeps_one_photo_when_all_are_bad():
    """Без фото товар не узнать совсем — последнее фото остаётся, и замер об этом сообщает."""
    base = {"p": [photo("1"), photo("2")]}
    after, removed, kept_last = catalog_after(base, {"1", "2"})
    assert [p.image_id for p in after["p"]] == ["1"]
    assert (removed, kept_last) == (1, 1)


def test_catalog_after_without_bad_photos_changes_nothing():
    base = {"p": [photo("1"), photo("2")]}
    after, removed, kept_last = catalog_after(base, {"99"})
    assert [p.image_id for p in after["p"]] == ["1", "2"]
    assert (removed, kept_last) == (0, 0)
