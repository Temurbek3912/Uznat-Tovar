"""app/pipeline/ml_runtime.py — запуск компонентов воркера без молчаливых подмен.

Фабрики ПОДДЕЛЬНЫЕ: проверяется политика (что обязательно, что можно заменить только по флагу, что видно в статусе),
а не настоящие модели. Настоящий запуск в Docker (Celery, модель) этими тестами не проверяется."""
from __future__ import annotations

import types
from pathlib import Path

import pytest

from app.pipeline import ml_runtime as mr

SETTINGS = types.SimpleNamespace(
    embedder=types.SimpleNamespace(name="e", weights_path="dinov2", embedding_dim=8),
    matcher=types.SimpleNamespace(index_path="models/index/c.faiss", top_k=5, match_threshold=0.7, unknown_threshold=0.4, margin_threshold=0.0),
)


def _factories(lock_check=lambda target: True, **broken):
    def maker(name, value):
        def make(*args):
            if name in broken:
                raise broken[name]
            return value
        return make
    return mr.Factories(
        face_blurrer=maker("face_blurrer", "blur"),
        embedder=maker("embedder", types.SimpleNamespace(embedding_dim=8)), debug_embedder=maker("debug", types.SimpleNamespace(embedding_dim=8)),
        index=maker("index", "index"), matcher=maker("matcher", "matcher"), lock_check=lock_check,
    )


def _build(env=None, lock_check=lambda target: True, **broken):
    return mr.build_runtime(SETTINGS, env or {}, _factories(lock_check, **broken))


def test_everything_ok_means_ready_and_every_component_is_reported():
    rt = _build()
    assert rt.ready and not rt.degraded and rt.problems() == []
    assert [c.name for c in rt.components] == ["face_blurrer", "embedder", "matcher"]       # детектора полок и OCR ценников больше нет
    assert not hasattr(rt, "price_ocr") and not hasattr(rt, "price_localizer")
    assert "готов к работе" in "\n".join(rt.summary_lines())
    rt.require()                                                                               # не бросает


def test_a_failing_face_blurrer_no_longer_hides_the_other_components():
    rt = _build(face_blurrer=AttributeError("module 'cv2' has no attribute 'CascadeClassifier'"))
    assert not rt.ready
    assert rt.component("face_blurrer").status == mr.FAILED and "CascadeClassifier" in rt.component("face_blurrer").error
    assert [rt.component(n).status for n in ("embedder", "matcher")] == [mr.OK] * 2  # раньше после этой ошибки остальное было None
    assert rt.embedder is not None and rt.matcher == "matcher"
    with pytest.raises(mr.MLNotReadyError) as err:
        rt.require()
    assert "face_blurrer" in str(err.value) and "CascadeClassifier" in str(err.value)
    rt.require("embedder")                                                          # задачам, которым блюр не нужен, он не мешает


def test_embedder_failure_same_policy_random_embeddings_only_by_flag():
    assert not _build(embedder=RuntimeError("no internet")).ready
    rt = _build({mr.ALLOW_DEBUG_EMBEDDER_ENV: "1"}, embedder=RuntimeError("no internet"))
    assert rt.ready and rt.component("embedder").status == mr.DEGRADED and rt.component("embedder").detail.startswith("СЛУЧАЙНЫЕ")


def test_matcher_cannot_be_built_without_an_embedder():
    rt = _build(embedder=RuntimeError("x"))
    assert rt.component("matcher").status == mr.FAILED and "эмбеддер" in rt.component("matcher").error


def test_status_file_round_trip_and_a_broken_runtime_is_not_ready(tmp_path):
    path = tmp_path / "s" / "status.json"
    mr.write_status(_build(), path)
    status = mr.read_status(path)
    assert status["ready"] is True and status["problems"] == [] and len(status["components"]) == 3 and status["pid"] > 0
    mr.write_status(_build(face_blurrer=RuntimeError("x")), path)
    assert mr.read_status(path)["ready"] is False and "face_blurrer" in mr.read_status(path)["problems"][0]
    mr.clear_status(path)
    assert mr.read_status(path) is None
    mr.clear_status(path)                                                                       # повторное удаление — не ошибка
    assert mr.status_path({mr.STATUS_ENV: "/x/y.json"}) == Path("/x/y.json") and mr.status_path({}) == Path(mr.DEFAULT_STATUS_FILE)


def test_preflight_stops_a_worker_with_broken_opencv(tmp_path):
    good_cv2 = types.SimpleNamespace(__version__="4.10.0")
    broken_cv2 = types.SimpleNamespace(__version__="5.0.0")                                     # как в контейнере: нет CascadeClassifier
    problems = mr.preflight(SETTINGS, {}, cv2_module=broken_cv2)
    assert any("CascadeClassifier" in p for p in problems)
    cascade_dir = tmp_path / "cv"
    cascade_dir.mkdir()
    (cascade_dir / "haarcascade_frontalface_default.xml").write_text("<x/>")
    ok_cv2 = types.SimpleNamespace(__version__="4.10.0", data=types.SimpleNamespace(haarcascades=str(cascade_dir)),
                                   CascadeClassifier=lambda path: types.SimpleNamespace(empty=lambda: False))
    assert mr.preflight(SETTINGS, {}, cv2_module=ok_cv2) == []
    assert good_cv2 is not None


# ------------------------------------------------------------------ healthcheck и compose

def test_worker_health_script_reads_the_status_file(tmp_path):
    from scripts import worker_health as wh
    path = tmp_path / "status.json"
    saved = mr.os.environ.get(mr.STATUS_ENV)
    mr.os.environ[mr.STATUS_ENV] = str(path)
    try:
        lines = []
        assert wh.main(out=lines.append) == 1 and "нет файла статуса" in lines[0]           # воркер ещё стартует или упал
        mr.write_status(_build(face_blurrer=RuntimeError("no cascade")), path)
        lines.clear()
        assert wh.main(out=lines.append) == 1 and "НЕ готов" in lines[0] and "no cascade" in "\n".join(lines)
        mr.write_status(_build({mr.ALLOW_DEBUG_EMBEDDER_ENV: "1"}, embedder=RuntimeError("x")), path)
        lines.clear()
        assert wh.main(out=lines.append) == 0 and "заменённые компоненты" in lines[0]
        mr.write_status(_build(), path)
        lines.clear()
        assert wh.main(out=lines.append) == 0 and lines == ["воркер готов"]
    finally:
        if saved is None:
            mr.os.environ.pop(mr.STATUS_ENV, None)
        else:
            mr.os.environ[mr.STATUS_ENV] = saved


def test_compose_worker_healthcheck_requires_readiness_not_just_ping():
    text = (Path(__file__).resolve().parent.parent / "docker-compose.yml").read_text(encoding="utf-8")
    worker = text[text.index("  worker:"):text.index("\nvolumes:\n  pgdata:")]            # воркер — последний сервис перед томами
    assert "python -m scripts.worker_health &&" in worker and "inspect ping" in worker
    assert "ALLOW_HEURISTIC" not in text                                                     # детектора полок больше нет


# --------------------------------------------------------------------------- блокировка индекса при запуске (2026-11-21)

def test_index_folder_without_file_locks_marks_matcher_replaced_with_a_clear_reason(caplog):
    """Папка индекса без блокировки файлов: воркер работает (поиск верен), но «matcher» помечен «заменён», причина — в статусе
    и журнале (без блокировки одновременная запись воркера и импорта теряет товары — tools/docker_lock_check.py, шаг 5)."""
    seen = []
    with caplog.at_level("ERROR"):
        rt = _build(lock_check=lambda target: seen.append(target) or False)
    comp = rt.component("matcher")
    assert rt.ready and rt.degraded
    assert comp.status == mr.DEGRADED and "НЕ ПОДДЕРЖИВАЕТ БЛОКИРОВКУ" in comp.detail and "models/" in comp.detail
    assert comp.detail.startswith("индекс: models/index/c.faiss")            # прежнее описание сохранено
    assert seen == [Path("models/index/c.faiss")]                             # тот же файл блокировки, что у записи индекса
    assert any("НЕ ПОДДЕРЖИВАЕТ БЛОКИРОВКУ" in r.getMessage() for r in caplog.records)
    status = rt.to_dict()
    assert status["degraded"] and any("БЛОКИРОВКУ" in c["detail"] for c in status["components"] if c["name"] == "matcher")
    assert any("[ЗАМЕНЁН ] matcher" in line for line in rt.summary_lines())


def test_working_or_unknown_file_lock_keeps_matcher_ok(caplog):
    working = _build(lock_check=lambda target: True).component("matcher")
    assert working.status == mr.OK and working.detail.endswith("; блокировка индекса: действует")   # видно в таблице при запуске
    with caplog.at_level("WARNING"):
        rt = _build(lock_check=lambda target: None)                          # проверить не удалось — только запись в журнал
    assert rt.component("matcher").status == mr.OK and not rt.degraded
    assert rt.component("matcher").detail.endswith("; блокировка индекса: не проверена")
    assert any("Не удалось проверить блокировку" in r.getMessage() for r in caplog.records)


def test_lock_is_not_checked_when_the_matcher_failed_or_index_is_in_memory():
    calls = []
    rt = _build(lock_check=lambda target: calls.append(target) or False, index=RuntimeError("индекс повреждён"))
    assert rt.component("matcher").status == mr.FAILED and calls == []
    in_memory = types.SimpleNamespace(**{**vars(SETTINGS), "matcher": types.SimpleNamespace(**{**vars(SETTINGS.matcher), "index_path": None})})
    rt = mr.build_runtime(in_memory, {}, _factories(lambda target: calls.append(target) or False))
    assert rt.component("matcher").status == mr.OK and calls == []


def test_default_factories_use_the_real_lock_check():
    from app.pipeline.index_store import lock_supported
    assert mr.default_factories().lock_check is lock_supported


def test_lock_supported_on_a_real_folder(tmp_path, monkeypatch):
    """Настоящая папка: блокировка действует; занята другим держателем — тоже «действует»; ENOLCK — «не поддерживается»;
    прочая ошибка — «не удалось проверить»."""
    import errno
    from app.pipeline import index_store
    target = tmp_path / "index" / "catalog.faiss"
    assert index_store.lock_supported(target) is True
    with index_store.IndexLock(target) as held:
        assert held.locked
        assert index_store.lock_supported(target) is True
    monkeypatch.setattr(index_store.IndexLock, "_warned_unsupported", True)   # не засорять журнал других тестов

    def no_lock(fh):
        raise OSError(errno.ENOLCK, "no locks")
    monkeypatch.setattr(index_store, "_try_lock", no_lock)
    assert index_store.lock_supported(target) is False

    def io_error(fh):
        raise OSError(errno.EIO, "io")
    monkeypatch.setattr(index_store, "_try_lock", io_error)
    assert index_store.lock_supported(target) is None
