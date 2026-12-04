"""
Обучение от продавца — замер «до» и «после» (пункт 5 пяти улучшений, решение владельца 05.12.2026).

Что проверяется. Когда программа отвечает «похоже» (uncertain), она показывает продавцу список кандидатов. Продавец
выбирает верный товар. После этого отпечаток снятого кадра добавляется к этому товару в поиск по виду — САМ СНИМОК НЕ
СОХРАНЯЕТСЯ (решение владельца: «только отпечаток»). Вопрос замера: становится ли поиск по виду от этого точнее.

Как считается (без моделей и без чтения фото: векторы уже посчитаны и лежат в кэше базы image_embeddings).

  * Берётся рабочая база ТОЛЬКО НА ЧТЕНИЕ (mode=ro). Ни база, ни каталог, ни индекс не меняются.
  * У каждого товара активные эталонные фото выстраиваются в твёрдом порядке (created_at, id). Первые --base штук —
    «каталог»: из них собирается индекс. Остальные — поток «снимков покупателя»: их программа видит впервые.
  * Поток идёт по кругу: сначала вторые фото всех товаров, потом третьи и так далее. Так обучение на раннем снимке
    успевает помочь поздним — как в магазине за день работы.
  * Каждый снимок сначала ОЦЕНИВАЕТСЯ, и только потом (в режиме «после») добавляется в поиск. Снимок никогда не помогает
    сам себе — иначе точность была бы завышена.
  * Решение «узнан / похоже / не узнал» принимает ТА ЖЕ ProductMatcher.decide (decide_match) с теми же порогами из
    config.yaml, что и в работающей программе. Правило двойника и правило запаса тоже работают.

«До» и «после» считаются в одном прогоне на одних и тех же векторах в одном и том же порядке, поэтому сравнимы напрямую.

Правило обучения («после»): учимся только там, где учится живая программа — ответ «похоже» И верный товар есть среди
показанных продавцу кандидатов (identify_service.CANDIDATES_SHOWN). Если верного товара в списке нет, продавцу нечего
нажать — и программа ничему не учится.

Запуск:

    .venv/Scripts/python.exe -m ml.benchmark_seller_learning
    .venv/Scripts/python.exe -m ml.benchmark_seller_learning --db data/lite/shop.db --base 1 --boot 2000
"""
from __future__ import annotations

import argparse
import json
import random
import sqlite3
import sys
from collections import defaultdict
from dataclasses import dataclass
from pathlib import Path

import numpy as np

from app.core.config import get_settings
from app.pipeline.matcher import NumpyCatalogIndex, ProductMatcher
from app.pipeline.ml_runtime import effective_match_threshold
from app.core.schemas import DetectionStatus
from app.services.identify_service import CANDIDATES_SHOWN

# что стало со снимком — словами владельца
OK = "узнан верно"
WRONG = "уверенная ошибка"
MAYBE_FIRST = "похоже, верный первым"
MAYBE_LIST = "похоже, верный в списке"
MAYBE_MISS = "похоже, верного нет"
NOT_FOUND = "не узнал"
ORDER = (OK, WRONG, MAYBE_FIRST, MAYBE_LIST, MAYBE_MISS, NOT_FOUND)


@dataclass(frozen=True)
class Photo:
    image_id: str
    product_id: str
    vector: np.ndarray


def live_version(db: sqlite3.Connection, index_ids_path: Path) -> str:
    """Версия модели, которой собран рабочий индекс: по паспорту модели из catalog.faiss.ids.json.
    Файла нет — берётся версия с наибольшим числом векторов в кэше."""
    counts = dict(db.execute("select model_version, count(*) from image_embeddings group by 1").fetchall())
    if index_ids_path.is_file():
        manifest = json.loads(index_ids_path.read_text(encoding="utf-8")).get("manifest") or {}
        model = manifest.get("model")
        if model:
            want = json.dumps(model, ensure_ascii=False, sort_keys=True)
            for version, raw in db.execute("select version, signature_json from embedding_models"):
                if json.dumps(json.loads(raw), ensure_ascii=False, sort_keys=True) == want:
                    return version
    if not counts:
        raise SystemExit("В базе нет посчитанных векторов (image_embeddings пуста) — замер невозможен")
    return max(counts, key=counts.get)


def load_photos(db: sqlite3.Connection, version: str, dim: int) -> dict[str, list[Photo]]:
    """Активные эталонные фото с вектором этой версии, по товарам, в твёрдом порядке (created_at, id).
    Товары в архиве пропускаются — их и живая программа не распознаёт."""
    rows = db.execute(
        """
        select pi.product_id, pi.id, e.vector
          from product_images pi
          join image_embeddings e on e.image_id = pi.id and e.model_version = ?
          join products p on p.id = pi.product_id
         where pi.is_active = 1 and pi.role = 'reference' and p.status != 'archived'
         order by pi.product_id, pi.created_at, pi.id
        """,
        (version,),
    ).fetchall()
    by_product: dict[str, list[Photo]] = defaultdict(list)
    for product_id, image_id, blob in rows:
        vector = np.frombuffer(blob, dtype="<f4")
        if vector.shape != (dim,):
            continue
        by_product[product_id].append(Photo(image_id, product_id, vector.astype(np.float32)))
    return dict(by_product)


def build_matcher(base: dict[str, list[Photo]], settings) -> ProductMatcher:
    index = NumpyCatalogIndex()
    for product_id, photos in base.items():
        index.add(product_id, np.stack([p.vector for p in photos]), [p.image_id for p in photos])
    m = settings.matcher                      # собирается ровно как в работающей программе (ml_runtime.factories)
    return ProductMatcher(index, top_k=m.top_k, match_threshold=effective_match_threshold(m),
                          unknown_threshold=m.unknown_threshold, margin_threshold=m.margin_threshold,
                          twin_threshold=float(getattr(m, "twin_threshold", 0.0) or 0.0))


def judge(matcher: ProductMatcher, photo: Photo) -> tuple[str, bool]:
    """Что программа ответит на этот снимок -> (исход, можно ли продавцу нажать верный товар)."""
    ranked = matcher.rank(photo.vector)
    decision = matcher.decide(ranked)
    shown = [pid for pid, _ in ranked[:CANDIDATES_SHOWN]]
    if decision.status == DetectionStatus.MATCHED:
        return (OK if decision.product_id == photo.product_id else WRONG), False
    if decision.status == DetectionStatus.UNKNOWN:
        return NOT_FOUND, False
    if decision.product_id == photo.product_id:
        return MAYBE_FIRST, True
    if photo.product_id in shown:
        return MAYBE_LIST, True
    return MAYBE_MISS, False


def run(stream: list[Photo], base: dict[str, list[Photo]], settings, *, learn: bool) -> list[tuple[str, str]]:
    """Прогон потока. learn=True — после оценки снимка его отпечаток добавляется к верному товару (выбор продавца).
    Возвращает (товар, исход) на каждый снимок: по товарам считается разброс."""
    matcher = build_matcher({pid: list(photos) for pid, photos in base.items()}, settings)
    out: list[tuple[str, str]] = []
    for photo in stream:
        outcome, teachable = judge(matcher, photo)
        out.append((photo.product_id, outcome))
        if learn and teachable:
            matcher.index.add(photo.product_id, photo.vector[None, :], [photo.image_id])
    return out


def share(results: list[tuple[str, str]], outcome: str) -> float:
    return 100.0 * sum(1 for _, o in results if o == outcome) / len(results) if results else 0.0


def bootstrap_gain(before: list[tuple[str, str]], after: list[tuple[str, str]], outcome: str, draws: int,
                   seed: int = 20261205) -> tuple[float, float]:
    """95-процентный интервал ПРИБАВКИ по товарам (все снимки товара берутся вместе: снимки одного товара не независимы)."""
    by_product: dict[str, list[tuple[bool, bool]]] = defaultdict(list)
    for (pid, b), (_, a) in zip(before, after):
        by_product[pid].append((b == outcome, a == outcome))
    products = list(by_product)
    rng = random.Random(seed)
    gains = []
    for _ in range(draws):
        picked = [by_product[products[rng.randrange(len(products))]] for _ in products]
        flat = [pair for group in picked for pair in group]
        if not flat:
            continue
        gains.append(100.0 * (sum(a for _, a in flat) - sum(b for b, _ in flat)) / len(flat))
    gains.sort()
    if not gains:
        return 0.0, 0.0
    return gains[int(0.025 * len(gains))], gains[min(len(gains) - 1, int(0.975 * len(gains)))]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Обучение от продавца: замер «до» и «после»")
    parser.add_argument("--db", default="data/lite/shop.db", help="рабочая база (открывается ТОЛЬКО на чтение)")
    parser.add_argument("--index-ids", default="data/lite/index/catalog.faiss.ids.json", help="список id рабочего индекса")
    parser.add_argument("--base", type=int, default=1, help="сколько первых фото товара считать «каталогом» (по умолчанию 1)")
    parser.add_argument("--min-photos", type=int, default=0,
                        help="поток берётся только у товаров, у которых фото не меньше этого числа (0 — у всех); "
                             "остальные товары целиком остаются в «каталоге» как соперники в поиске")
    parser.add_argument("--boot", type=int, default=2000, help="сколько раз пересобирать выборку для интервала")
    parser.add_argument("--csv", default="", help="куда выписать исход каждого снимка (необязательно)")
    args = parser.parse_args(argv)

    settings = get_settings()
    db_path = Path(args.db).resolve()
    if not db_path.is_file():
        print(f"Базы нет: {db_path}", file=sys.stderr)
        return 2
    db = sqlite3.connect(f"file:{db_path.as_posix()}?mode=ro", uri=True)
    try:
        version = live_version(db, Path(args.index_ids))
        dim = db.execute("select dim from image_embeddings where model_version = ? limit 1", (version,)).fetchone()
        if dim is None:
            print(f"Для версии модели {version} векторов в кэше нет", file=sys.stderr)
            return 2
        by_product = load_photos(db, version, int(dim[0]))
    finally:
        db.close()

    # Товар с малым числом фото целиком уходит в «каталог»: он остаётся соперником в поиске, но потока не даёт. Иначе при
    # большом --base у таких товаров в потоке остаётся один снимок, учиться не на чем, и замер показывает «ничего» там,
    # где просто нечего измерить.
    deep = {pid: photos for pid, photos in by_product.items() if len(photos) >= args.min_photos}
    base = {pid: (photos[: args.base] if pid in deep else photos) for pid, photos in by_product.items() if photos}
    tails = {pid: photos[args.base:] for pid, photos in deep.items()}
    depth = max((len(t) for t in tails.values()), default=0)
    stream: list[Photo] = []
    for step in range(depth):                       # по кругу: вторые фото всех товаров, затем третьи и так далее
        for pid in sorted(tails):
            if step < len(tails[pid]):
                stream.append(tails[pid][step])
    if not stream:
        print("Нечего проверять: у товаров нет фото сверх «каталога»", file=sys.stderr)
        return 2

    before = run(stream, base, settings, learn=False)
    after = run(stream, base, settings, learn=True)

    taught = sum(1 for _, o in before if o in (MAYBE_FIRST, MAYBE_LIST))
    print(f"Версия модели: {version}")
    print(f"Товаров в каталоге: {len(base)}; фото-эталонов: {sum(len(v) for v in base.values())}; "
          f"товаров с потоком: {len(tails)}; снимков в потоке: {len(stream)} "
          f"(в «каталоге» первые {args.base} фото товара, отбор --min-photos {args.min_photos})")
    print(f"Порог «узнан»: {settings.matcher.match_threshold}; «не узнал»: {settings.matcher.unknown_threshold}; "
          f"запас: {settings.matcher.margin_threshold}; двойник: {settings.matcher.twin_threshold}")
    print(f"Случаев, где продавец мог нажать верный товар (по замеру «до»): {taught}\n")
    width = max(len(o) for o in ORDER)
    print(f"{'исход':<{width}} | {'до':>14} | {'после':>14} | {'разница':>9}")
    print("-" * (width + 48))
    for outcome in ORDER:
        b, a = share(before, outcome), share(after, outcome)
        nb = sum(1 for _, o in before if o == outcome)
        na = sum(1 for _, o in after if o == outcome)
        print(f"{outcome:<{width}} | {nb:>5} ({b:>5.1f} %) | {na:>5} ({a:>5.1f} %) | {a - b:>+8.1f}")
    low, high = bootstrap_gain(before, after, OK, args.boot)
    print(f"\nПрибавка «{OK}»: {share(after, OK) - share(before, OK):+.1f} процентных пункта, "
          f"95-процентный интервал по товарам [{low:+.1f}; {high:+.1f}]")
    lw, hg = bootstrap_gain(before, after, WRONG, args.boot)
    print(f"Изменение «{WRONG}»: {share(after, WRONG) - share(before, WRONG):+.1f} процентных пункта, "
          f"95-процентный интервал по товарам [{lw:+.1f}; {hg:+.1f}]")

    if args.csv:
        out = Path(args.csv)
        out.parent.mkdir(parents=True, exist_ok=True)
        with open(out, "w", encoding="utf-8", newline="") as fh:
            fh.write("image_id,product_id,before,after\n")
            for photo, (_, b), (_, a) in zip(stream, before, after):
                fh.write(f"{photo.image_id},{photo.product_id},{b},{a}\n")
        print(f"\nПоштучно: {out}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
