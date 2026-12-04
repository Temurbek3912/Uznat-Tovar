"""
Обучение от продавца — проверка ВСЕЙ цепочки задачи воркера (app/worker.learn_from_seller_task), а не только чистых функций.

Проверяется на настоящей базе (SQLite во временной папке) и настоящем индексе (NumpyCatalogIndex), с подставной моделью:
  * выбор продавца -> вектор в индексе у ВЕРНОГО товара, запись о фото в базе БЕЗ файла (storage_path=None) и вектор в кэше;
  * второе нажатие по той же подсказке ничего не добавляет (подсказка одноразовая, индекс удалять векторы не умеет);
  * товар, которого программа не показывала, отвергается — чужой запрос не может привязать снимок к любому товару;
  * пересборка индекса из кэша выученное СОХРАНЯЕТ (фото для этого не нужны — его и не сохраняли).
"""
from __future__ import annotations

import numpy as np
import pytest

pytest.importorskip("celery")
pytest.importorskip("sqlalchemy")

from app.db.models import Base, ImageEmbedding, Product, ProductImage       # noqa: E402
from app.pipeline.matcher import NumpyCatalogIndex, ProductMatcher          # noqa: E402
from app.services import seller_learning as sl                              # noqa: E402

DIM = 8


class FakeEmbedder:
    """Подставная модель: учиться от продавца моделью не нужно — вектор уже посчитан при распознавании."""

    dim = DIM

    def model_signature(self) -> dict:
        return {"name": "test-embedder", "dim": DIM, "normalization": "l2", "preprocess": "test", "weights": "test"}


def _unit(seed: int) -> np.ndarray:
    rng = np.random.default_rng(seed)
    vec = rng.normal(size=DIM).astype(np.float32)
    return vec / np.linalg.norm(vec)


@pytest.fixture()
def world(tmp_path, monkeypatch):
    """Воркер с настоящей базой и индексом во временной папке; рабочая база магазина не трогается."""
    from sqlalchemy import create_engine
    from sqlalchemy.orm import sessionmaker

    import app.worker as worker

    engine = create_engine(f"sqlite:///{(tmp_path / 'test.db').as_posix()}")
    Base.metadata.create_all(engine)
    Session = sessionmaker(bind=engine)

    index = NumpyCatalogIndex()
    index.add("p1", _unit(1)[None, :], ["upload:P1/a.jpg"])
    index.add("p2", _unit(2)[None, :], ["upload:P2/a.jpg"])
    matcher = ProductMatcher(index, top_k=5, match_threshold=0.84, unknown_threshold=0.7)
    index_path = str(tmp_path / "index" / "catalog.faiss")

    embedder = FakeEmbedder()
    monkeypatch.setattr(worker, "SessionLocal", Session)
    monkeypatch.setattr(worker, "_matcher", matcher)
    monkeypatch.setattr(worker, "_embedder", embedder)
    monkeypatch.setattr(worker, "_require_ml", lambda *names: None)
    monkeypatch.setattr(worker, "_refresh_index", lambda: None)
    monkeypatch.setattr(worker, "_index_path", lambda: index_path)
    monkeypatch.setattr(worker, "_index_dim", lambda: DIM)
    monkeypatch.setattr("app.pipeline.embedder.model_signature", lambda e: e.model_signature())

    db = Session()
    db.add(Product(id="p1", sku="P1", name="Кола 0,5 л", brand="Coca-Cola", category="Напитки"))
    db.add(Product(id="p2", sku="P2", name="Кола 1 л", brand="Coca-Cola", category="Напитки"))
    db.commit()
    db.close()

    store = {}

    class Frames:
        def put(self, data: bytes) -> str:
            store["id"] = "hintid1234"
            store["data"] = bytes(data)
            return "hintid1234"

        def take(self, hint_id: str):
            return store.pop("data", None) if hint_id == store.get("id") else None

    frames = Frames()
    monkeypatch.setattr("app.core.frame_store.get_frame_store", lambda: frames)
    return worker, Session, matcher, frames, index_path


def _put_hint(frames, *, vector, sha256="ab" * 32, candidates=("p2", "p1")) -> str:
    return sl.learn_ref(frames.put(sl.pack(sl.Hint(vector=vector, sha256=sha256, candidates=candidates))))


def test_sellers_choice_adds_the_vector_to_the_right_product(world):
    worker, Session, matcher, frames, _path = world
    shot = _unit(7)
    ref = _put_hint(frames, vector=shot)

    out = worker.learn_from_seller_task.run(ref, "p2")
    assert out == {"product_id": "p2", "learned": True}

    # вектор встал в индекс ИМЕННО к выбранному товару
    vectors, sources = matcher.index.product_vectors("p2")
    assert len(vectors) == 2 and np.allclose(vectors[1], shot, atol=1e-6)
    assert sources[1] == sl.source_ref("ab" * 32) and sl.is_learned_source(sources[1])
    assert len(matcher.index.product_vectors("p1")[0]) == 1          # чужому товару ничего не досталось

    # запись о фото есть, а файла нет и не было: снимок не сохраняется (решение владельца «только отпечаток»)
    db = Session()
    try:
        row = db.query(ProductImage).filter(ProductImage.product_id == "p2").one()
        assert row.storage_path is None and row.original_name is None
        assert row.sha256 == "ab" * 32 and row.role == "reference" and row.is_active
        cached = db.query(ImageEmbedding).filter(ImageEmbedding.image_id == row.id).one()
        assert cached.dim == DIM and np.allclose(np.frombuffer(cached.vector, dtype="<f4"), shot, atol=1e-6)
    finally:
        db.close()


def test_the_same_hint_cannot_be_used_twice(world):
    worker, _Session, matcher, frames, _path = world
    ref = _put_hint(frames, vector=_unit(7))
    assert worker.learn_from_seller_task.run(ref, "p2")["learned"] is True
    with pytest.raises(sl.LearnError) as exc:
        worker.learn_from_seller_task.run(ref, "p2")                  # подсказка уже забрана из памяти
    assert exc.value.code == "learn_expired"
    assert len(matcher.index.product_vectors("p2")[0]) == 2           # второй раз тот же вектор не добавился


def test_the_same_shot_is_not_learned_twice_even_with_a_fresh_hint(world):
    """Два продавца нажали по одному и тому же кадру: вектор добавляется один раз (индекс удалять не умеет)."""
    worker, _Session, matcher, frames, _path = world
    shot = _unit(7)
    assert worker.learn_from_seller_task.run(_put_hint(frames, vector=shot), "p2")["learned"] is True
    again = worker.learn_from_seller_task.run(_put_hint(frames, vector=shot), "p2")
    assert again == {"product_id": "p2", "learned": False}
    assert len(matcher.index.product_vectors("p2")[0]) == 2


def test_a_product_that_was_never_offered_is_refused(world):
    worker, Session, matcher, frames, _path = world
    ref = _put_hint(frames, vector=_unit(7), candidates=("p1",))
    with pytest.raises(sl.LearnError) as exc:
        worker.learn_from_seller_task.run(ref, "p2")
    assert exc.value.code == "learn_not_offered"
    assert len(matcher.index.product_vectors("p2")[0]) == 1
    db = Session()
    try:
        assert db.query(ProductImage).count() == 0
    finally:
        db.close()


def test_an_unknown_product_is_refused(world):
    worker, _Session, _matcher, frames, _path = world
    ref = _put_hint(frames, vector=_unit(7), candidates=("p9",))
    with pytest.raises(sl.LearnError) as exc:
        worker.learn_from_seller_task.run(ref, "p9")
    assert exc.value.code == "product_not_found"


def test_a_vector_of_the_wrong_size_is_refused(world):
    worker, _Session, matcher, frames, _path = world
    ref = _put_hint(frames, vector=np.ones(DIM + 3, dtype=np.float32))
    with pytest.raises(sl.LearnError) as exc:
        worker.learn_from_seller_task.run(ref, "p2")
    assert exc.value.code == "learn_dim_mismatch"
    assert len(matcher.index.product_vectors("p2")[0]) == 1


def test_learned_vector_survives_rebuilding_the_index_from_the_cache(world):
    """Главное следствие записи в базу: пересборка индекса выученное не теряет, хотя фото нет."""
    worker, Session, matcher, frames, _path = world
    shot = _unit(7)
    worker.learn_from_seller_task.run(_put_hint(frames, vector=shot), "p2")

    db = Session()
    try:
        from app.services.product_images import PhotoRegistry, model_version, plan_rebuild
        plan = plan_rebuild(PhotoRegistry(db), ["p1", "p2"], model_version(FakeEmbedder().model_signature()))
    finally:
        db.close()
    learned = [item for item in plan.cached if sl.is_learned_source(item.source)]
    assert len(learned) == 1 and not plan.missing          # вектор берётся из кэша: фото для пересборки не нужно
    assert learned[0].product_id == "p2" and learned[0].storage_path is None
    assert np.allclose(learned[0].vector, shot, atol=1e-6)
