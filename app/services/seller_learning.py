"""
Программа учится от продавца (пункт 5 пяти улучшений; решение владельца 05.12.2026).

Как это работает для человека. Программа ответила «похоже» и показала список товаров. Продавец нажал верный — и поиск по
виду запоминает этот ракурс: в следующий раз такой же товар узнаётся уверенно.

РЕШЕНИЕ ВЛАДЕЛЬЦА — «только отпечаток». Снимки делают покупатели своими телефонами, поэтому сам снимок НЕ СОХРАНЯЕТСЯ
нигде: ни в каталоге, ни во временном хранилище, ни в резервной копии. Запоминается только отпечаток — строка из 768
чисел, по которой фото обратно не собрать: ни лица, ни рук, ни обстановки магазина в ней нет. Поэтому обучение модели
(ml/finetune_embedder.py — часы счёта на отдельной видеокарте, ручная проверка и установка) здесь не нужно: поиск по виду
сравнивает отпечатки, и новый отпечаток работает сразу.

Что обеспечено здесь:
  * отпечаток живёт в том же хранилище в памяти, что и кадр (app/core/frame_store.py: отдельный Redis без сохранения на
    диск или память процесса), не дольше FRAME_TTL_SECONDS — 2 минуты. Не нажал за это время — программа просто ничему
    не научилась, ошибки человек не увидит;
  * отпечаток забирается «прочитать и удалить» (take): одно нажатие — одна запись, повтор ничего не добавит;
  * к товару можно привязать только тот отпечаток, который программа сама показала этому человеку: вместе с отпечатком
    запоминается список показанных кандидатов, и товар не из этого списка отвергается (иначе чужой запрос мог бы
    привязать любой снимок к любому товару и испортить поиск);
  * учимся только на ответе «похоже». На «узнан» продавцу нечего подтверждать, а на «не узнал» верного товара в списке
    нет — учиться не на чем.

Запись в базу: product_images со storage_path=None (файла нет — он и не сохранялся) и кэш вектора image_embeddings. База —
источник истины: пересборка индекса из кэша (rebuild_from_cache) сохраняет выученные отпечатки, фото для этого не нужны.

Модуль чистый: ни FastAPI, ни SQLAlchemy, ни Celery — поэтому проверяется офлайн (tests/test_seller_learning.py).
Проводка: app/worker.learn_from_seller_task и POST /api/v1/catalog/identify/confirm.
"""
from __future__ import annotations

import json
from dataclasses import dataclass

import numpy as np

LEARN_REF_PREFIX = "learn:"
MAX_CANDIDATES = 8               # показываем трёх (identify_service.CANDIDATES_SHOWN); запас — на случай, если станет больше
SOURCE_PREFIX = "learned:"       # source_ref вектора в индексе: «выучено с подсказки продавца»


class LearnError(Exception):
    """Подсказку продавца принять нельзя. Текст безопасен для журнала: ни отпечатка, ни снимка в нём нет."""

    def __init__(self, message: str, *, code: str):
        super().__init__(message)
        self.code = code


@dataclass(frozen=True)
class Hint:
    """Отпечаток кадра, который программа показала человеку, и список товаров, которые она ему предложила."""

    vector: np.ndarray
    sha256: str                  # SHA-256 того кадра: по нему один и тот же снимок не запишется к товару дважды
    candidates: tuple[str, ...]


def learn_ref(hint_id: str) -> str:
    return LEARN_REF_PREFIX + hint_id


def is_learn_ref(ref: object) -> bool:
    return isinstance(ref, str) and ref.startswith(LEARN_REF_PREFIX) and 8 <= len(ref) - len(LEARN_REF_PREFIX) <= 64


def learn_id_of(ref: str) -> str:
    if not is_learn_ref(ref):
        raise LearnError("Неверная ссылка на подсказку.", code="learn_bad_ref")
    return ref[len(LEARN_REF_PREFIX):]


def pack(hint: Hint) -> bytes:
    """Отпечаток + список кандидатов -> байты для хранилища в памяти. Вектор — float32 little-endian, как в кэше базы."""
    vector = np.asarray(hint.vector, dtype="<f4").ravel()
    if vector.size == 0:
        raise LearnError("Пустой отпечаток.", code="learn_no_vector")
    head = json.dumps({"sha256": hint.sha256, "candidates": list(hint.candidates)[:MAX_CANDIDATES],
                       "dim": int(vector.size)}, ensure_ascii=False).encode("utf-8")
    return len(head).to_bytes(4, "big") + head + vector.tobytes()


def unpack(data: bytes) -> Hint:
    if data is None or len(data) < 4:
        raise LearnError("Подсказка устарела — покажите товар ещё раз.", code="learn_expired")
    size = int.from_bytes(data[:4], "big")
    if size <= 0 or 4 + size > len(data):
        raise LearnError("Подсказка испорчена.", code="learn_broken")
    try:
        head = json.loads(data[4:4 + size].decode("utf-8"))
        dim = int(head["dim"])
        vector = np.frombuffer(data[4 + size:], dtype="<f4")
    except Exception as exc:  # noqa: BLE001 — любая порча хранилища: учиться не на чем
        raise LearnError("Подсказка испорчена.", code="learn_broken") from exc
    if vector.shape != (dim,):
        raise LearnError("Подсказка испорчена.", code="learn_broken")
    return Hint(vector=vector.astype(np.float32), sha256=str(head.get("sha256") or ""),
                candidates=tuple(str(c) for c in (head.get("candidates") or [])))


def check_choice(hint: Hint, product_id: str) -> None:
    """Товар, который нажал продавец, должен быть среди показанных ему кандидатов — иначе отпечаток к нему не привязывается."""
    if not product_id:
        raise LearnError("Не указан товар.", code="learn_no_product")
    if product_id not in hint.candidates:
        raise LearnError("Этот товар программа не предлагала — подсказка не принята.", code="learn_not_offered")


def source_ref(sha256: str) -> str:
    """Источник вектора в индексе. Виден владельцу в сверке индекса: сразу понятно, что вектор выучен с подсказки продавца."""
    return SOURCE_PREFIX + (sha256 or "")[:16]


def is_learned_source(ref: object) -> bool:
    return isinstance(ref, str) and ref.startswith(SOURCE_PREFIX)


def hint_for(result: dict, product_ids: list[str]) -> bool:
    """Нужно ли вообще готовить подсказку по этому ответу: учимся только на «похоже» и только когда есть из чего выбирать."""
    return bool(result.get("status") == "uncertain" and product_ids)
