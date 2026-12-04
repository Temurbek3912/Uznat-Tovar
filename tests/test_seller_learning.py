"""
Обучение от продавца (app/services/seller_learning.py): проверка чистой логики без FastAPI, SQLAlchemy и Celery.

Главное, что здесь закреплено: отпечаток можно привязать ТОЛЬКО к товару, который программа сама показала этому человеку;
подсказка годится один раз; снимок в подсказке не хранится — только числа.
"""
from __future__ import annotations

import numpy as np
import pytest

from app.services import seller_learning as sl


def _hint(dim: int = 8, candidates: tuple[str, ...] = ("p1", "p2", "p3")) -> sl.Hint:
    return sl.Hint(vector=np.arange(dim, dtype=np.float32) / dim, sha256="ab" * 32, candidates=candidates)


def test_pack_unpack_keeps_vector_and_candidates():
    hint = _hint()
    back = sl.unpack(sl.pack(hint))
    assert np.allclose(back.vector, hint.vector)
    assert back.sha256 == hint.sha256
    assert back.candidates == hint.candidates
    assert back.vector.dtype == np.float32


def test_packed_hint_holds_no_photo():
    """В подсказке лежат только числа отпечатка и номера товаров: самого снимка там нет (решение «только отпечаток»)."""
    data = sl.pack(_hint())
    assert len(data) < 4096                         # 8 чисел + заголовок: кадру такого размера взяться негде
    assert b"\xff\xd8\xff" not in data              # начало JPEG


def test_pack_refuses_empty_vector():
    with pytest.raises(sl.LearnError) as exc:
        sl.pack(sl.Hint(vector=np.zeros((0,), dtype=np.float32), sha256="a" * 64, candidates=("p1",)))
    assert exc.value.code == "learn_no_vector"


@pytest.mark.parametrize("data", [b"", b"\x00\x00\x00\x05", None])
def test_unpack_expired_or_short(data):
    with pytest.raises(sl.LearnError) as exc:
        sl.unpack(data)
    assert exc.value.code in ("learn_expired", "learn_broken")


def test_unpack_broken_vector_length():
    data = sl.pack(_hint())
    with pytest.raises(sl.LearnError) as exc:
        sl.unpack(data[:-4])                        # кусок вектора потерян
    assert exc.value.code == "learn_broken"


def test_unpack_broken_header():
    with pytest.raises(sl.LearnError) as exc:
        sl.unpack((9).to_bytes(4, "big") + b"not json!" + b"\x00" * 32)
    assert exc.value.code == "learn_broken"


def test_choice_must_be_among_shown_candidates():
    hint = sl.unpack(sl.pack(_hint()))
    sl.check_choice(hint, "p2")                     # показывали — можно
    with pytest.raises(sl.LearnError) as exc:
        sl.check_choice(hint, "p9")                 # не показывали — нельзя: иначе любой снимок привязался бы к любому товару
    assert exc.value.code == "learn_not_offered"


def test_choice_without_product():
    with pytest.raises(sl.LearnError) as exc:
        sl.check_choice(_hint(), "")
    assert exc.value.code == "learn_no_product"


def test_candidates_are_capped():
    many = tuple(f"p{n}" for n in range(50))
    back = sl.unpack(sl.pack(sl.Hint(vector=np.ones(4, dtype=np.float32), sha256="c" * 64, candidates=many)))
    assert len(back.candidates) == sl.MAX_CANDIDATES
    with pytest.raises(sl.LearnError):
        sl.check_choice(back, "p49")                # за пределами запаса — не принимается


def test_learn_ref_round_trip():
    ref = sl.learn_ref("abcdefghij")
    assert sl.is_learn_ref(ref)
    assert sl.learn_id_of(ref) == "abcdefghij"


@pytest.mark.parametrize("ref", ["", "learn:short", "frame:abcdefghij", "abcdefghij", None, 7])
def test_bad_learn_refs_rejected(ref):
    assert not sl.is_learn_ref(ref)
    with pytest.raises(sl.LearnError):
        sl.learn_id_of(ref if isinstance(ref, str) else "")


def test_source_ref_marks_learned_vectors():
    ref = sl.source_ref("de" * 32)
    assert sl.is_learned_source(ref)
    assert ref == "learned:" + "de" * 8
    assert not sl.is_learned_source("upload:папка/файл.jpg")


def test_learns_only_on_uncertain():
    shown = ["p1", "p2"]
    assert sl.hint_for({"status": "uncertain"}, shown)
    assert not sl.hint_for({"status": "matched"}, shown)        # продавцу нечего подтверждать
    assert not sl.hint_for({"status": "unknown"}, shown)        # верного товара в списке нет
    assert not sl.hint_for({"status": "not_in_catalog"}, shown)
    assert not sl.hint_for({"status": "uncertain"}, [])         # выбирать не из чего
