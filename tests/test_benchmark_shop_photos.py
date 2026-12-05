"""Замер точности на снимках магазина (ml/benchmark_shop_photos.py): чтение разметки, интервалы, «чужие» товары."""
from __future__ import annotations

import numpy as np
import pytest

from app.core.schemas import DetectionStatus
from app.pipeline.matcher import MatchResult
from ml.benchmark_shop_photos import (FOREIGN_HONEST, FOREIGN_MAYBE, FOREIGN_WRONG, bootstrap_share, is_yes,
                                      judge_foreign, read_etalony, read_labels)

LABELS_HEAD = "product_key,photos,example_file,product_id,foreign,note\n"
PHOTOS_HEAD = "file,group,product_key,model_name,model_brand,model_volume,readable\n"


def write(tmp_path, labels: str, photos: str):
    (tmp_path / "labels.csv").write_text(LABELS_HEAD + labels, encoding="utf-8")
    (tmp_path / "photos.csv").write_text(PHOTOS_HEAD + photos, encoding="utf-8")
    return tmp_path


class FakeMatcher:
    """Отвечает заранее заданным решением: проверяется только раскладка исходов, без моделей."""

    def __init__(self, status: DetectionStatus, product_id: str = "p"):
        self.result = MatchResult(status=status, product_id=product_id, score=0.9)

    def rank(self, _vector, k=None):
        return [("p", 0.9)]

    def decide(self, _ranked):
        return self.result


# ------------------------------------------------------------------ чтение разметки


def test_read_labels_takes_the_product_a_person_wrote(tmp_path):
    root = write(tmp_path, "cola|1.5l|,2,a.jpg,prod-1,,\n", "a.jpg,0,cola|1.5l|,,,,да\nb.jpg,0,cola|1.5l|,,,,да\n")
    product_of, foreign_of, key_of = read_labels(root)
    assert product_of == {"a.jpg": "prod-1", "b.jpg": "prod-1"}
    assert foreign_of == {}
    assert key_of == {"a.jpg": "cola|1.5l|", "b.jpg": "cola|1.5l|"}


def test_read_labels_marks_foreign_products(tmp_path):
    root = write(tmp_path, "rb|0.25l|,1,a.jpg,,да,\n", "a.jpg,0,rb|0.25l|,,,,да\n")
    product_of, foreign_of, _key = read_labels(root)
    assert (product_of, foreign_of) == ({}, {"a.jpg": True})


def test_read_labels_skips_frames_left_undecided(tmp_path):
    """Группа без решения человека (ни товара, ни «чужой») в замер не идёт — иначе цифры будут выдуманными."""
    root = write(tmp_path, "x||,1,a.jpg,,,\n", "a.jpg,0,x||,,,,да\n")
    product_of, foreign_of, _key = read_labels(root)
    assert (product_of, foreign_of) == ({}, {})


def test_read_labels_ignores_frames_of_an_unknown_group(tmp_path):
    root = write(tmp_path, "x||,1,a.jpg,prod-1,,\n", "a.jpg,0,x||,,,,да\nz.jpg,1,нет-такой,,,,да\n")
    product_of, _foreign, key_of = read_labels(root)
    assert product_of == {"a.jpg": "prod-1"}
    assert "z.jpg" not in key_of


def test_foreign_wins_over_a_filled_product_id(tmp_path):
    root = write(tmp_path, "x||,1,a.jpg,prod-1,да,\n", "a.jpg,0,x||,,,,да\n")
    product_of, foreign_of, _key = read_labels(root)
    assert (product_of, foreign_of) == ({}, {"a.jpg": True})


def test_is_yes_understands_the_words_a_person_writes():
    assert is_yes("да") and is_yes(" ДА ") and is_yes("yes") and is_yes("1")
    assert not is_yes("") and not is_yes("нет") and not is_yes("no")


# ------------------------------------------------------------- кадры, ушедшие в эталоны


def test_etalon_frames_are_read_from_the_file_column(tmp_path):
    """Кадры, которые легли в каталог эталонами, замер должен пропускать: иначе кадр сравнивается сам с собой."""
    path = tmp_path / "etalony.csv"
    path.write_text("sku,file,frame\nSHOP-1,a.jpg,1\nSHOP-1, b.jpg ,2\nSHOP-2,,3\n", encoding="utf-8")
    assert read_etalony(path) == {"a.jpg", "b.jpg"}


def test_etalon_list_without_a_file_column_stops_the_measurement(tmp_path):
    """Молча считать весь набор нельзя: цифры вышли бы завышенными, и никто бы этого не увидел."""
    path = tmp_path / "etalony.csv"
    path.write_text("sku,kadr\nSHOP-1,a.jpg\n", encoding="utf-8")
    with pytest.raises(SystemExit):
        read_etalony(path)


def test_a_missing_etalon_list_stops_the_measurement(tmp_path):
    with pytest.raises(SystemExit):
        read_etalony(tmp_path / "нет-такого.csv")


# ------------------------------------------------------------------ «чужие» товары


def test_foreign_product_recognised_as_a_catalog_one_is_a_confident_mistake():
    assert judge_foreign(FakeMatcher(DetectionStatus.MATCHED), np.zeros(4, dtype=np.float32)) == FOREIGN_WRONG


def test_foreign_product_refused_is_the_honest_answer():
    assert judge_foreign(FakeMatcher(DetectionStatus.UNKNOWN), np.zeros(4, dtype=np.float32)) == FOREIGN_HONEST


def test_foreign_product_shown_as_a_list_is_neither_right_nor_a_mistake():
    assert judge_foreign(FakeMatcher(DetectionStatus.UNCERTAIN), np.zeros(4, dtype=np.float32)) == FOREIGN_MAYBE


# ------------------------------------------------------------------ интервалы


def test_bootstrap_share_covers_the_measured_share():
    results = [("p1", "ok")] * 10 + [("p2", "miss")] * 10
    low, high = bootstrap_share(results, "ok", draws=400)
    assert low <= 50.0 <= high


def test_bootstrap_share_without_mistakes_is_not_written_as_zero_to_zero():
    """Ноль ошибок на 20 кадрах не значит «ошибок не бывает»: верхняя граница — «правило трёх», около 3/n."""
    results = [(f"p{i}", "ok") for i in range(20)]
    low, high = bootstrap_share(results, "wrong", draws=200)
    assert low == 0.0
    assert 10.0 < high < 20.0


def test_bootstrap_share_of_a_single_product_is_wide():
    """Все кадры одного товара: выборка по товарам всегда берёт его целиком, поэтому разброса нет — и это честно
    видно, доля совпадает с измеренной."""
    results = [("p1", "ok"), ("p1", "miss")]
    assert bootstrap_share(results, "ok", draws=100) == (50.0, 50.0)


def test_bootstrap_share_of_nothing_is_zero():
    assert bootstrap_share([], "ok", draws=10) == (0.0, 0.0)
