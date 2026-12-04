"""
Сколько фото нужно товару — замер для подсказки «мало фото» (этап 3, пункт 2 плана 2026-11-28).

Зачем. На странице «Товары» появился отбор «мало фото»: товары, которые программа узнаёт по одному-двум эталонным фото.
Порог «мало» нельзя придумать — он должен быть замерен. Этот замер отвечает на один вопрос: насколько точнее узнаётся
товар, у которого в каталоге 1, 2, 3 или 4 эталонных фото.

Как считается (без моделей и без чтения фото: векторы уже посчитаны и лежат в кэше базы image_embeddings).

  * Рабочая база открывается ТОЛЬКО НА ЧТЕНИЕ (mode=ro). Ни база, ни каталог, ни индекс не меняются.
  * У каждого товара активные эталонные фото выстраиваются в твёрдом порядке (created_at, id).
  * «Глубокие» товары — у которых фото хотя бы --max-base + 1. Их последние фото (всё, что после --max-base) НИКОГДА не
    попадают в каталог: это проверочные снимки. Набор проверочных снимков ОДИН И ТОТ ЖЕ для всех k, поэтому числа по k
    сравнимы напрямую.
  * Для каждого k от 1 до --max-base собирается свой каталог: у «глубоких» товаров берутся первые k фото, у остальных —
    все их фото (они остаются соперниками в поиске, как в настоящем магазине).
  * Решение «узнан / похоже / не узнал» принимает ТА ЖЕ ProductMatcher.decide с теми же порогами из config.yaml, что и в
    работающей программе. Правило двойника и правило запаса тоже работают.
  * Разброс (95-процентный интервал) считается ПО ТОВАРАМ: снимки одного товара не независимы.

Запуск:

    .venv/Scripts/python.exe -m ml.benchmark_photo_coverage
    .venv/Scripts/python.exe -m ml.benchmark_photo_coverage --db data/lite/shop.db --max-base 4 --boot 2000
"""
from __future__ import annotations

import argparse
import sqlite3
import sys
from collections import Counter, defaultdict
from pathlib import Path

from app.core.config import get_settings
from app.core.schemas import DetectionStatus
from app.services.identify_service import CANDIDATES_SHOWN
from ml.benchmark_seller_learning import (
    MAYBE_FIRST,
    MAYBE_LIST,
    MAYBE_MISS,
    NOT_FOUND,
    OK,
    ORDER,
    WRONG,
    Photo,
    bootstrap_gain,
    build_matcher,
    live_version,
    load_photos,
    share,
)


def outcome_of(matcher, photo: Photo) -> str:
    """Что программа ответит на этот проверочный снимок — словами владельца."""
    ranked = matcher.rank(photo.vector)
    decision = matcher.decide(ranked)
    if decision.status == DetectionStatus.MATCHED:
        return OK if decision.product_id == photo.product_id else WRONG
    if decision.status == DetectionStatus.UNKNOWN:
        return NOT_FOUND
    if decision.product_id == photo.product_id:
        return MAYBE_FIRST
    return MAYBE_LIST if photo.product_id in [pid for pid, _ in ranked[:CANDIDATES_SHOWN]] else MAYBE_MISS


def run_for(k: int, deep: dict[str, list[Photo]], shallow: dict[str, list[Photo]], check: list[Photo], settings) -> list[tuple[str, str]]:
    """Один прогон: в каталоге у «глубоких» товаров первые k фото, у остальных — все. Возвращает (товар, исход) на снимок."""
    base = {pid: photos[:k] for pid, photos in deep.items()}
    base.update(shallow)
    matcher = build_matcher(base, settings)
    return [(photo.product_id, outcome_of(matcher, photo)) for photo in check]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Сколько фото нужно товару: точность при 1, 2, 3, 4 эталонных фото")
    parser.add_argument("--db", default="data/lite/shop.db", help="рабочая база (открывается ТОЛЬКО на чтение)")
    parser.add_argument("--index-ids", default="data/lite/index/catalog.faiss.ids.json", help="список id рабочего индекса")
    parser.add_argument("--max-base", type=int, default=4, help="до скольких фото в каталоге считать (по умолчанию 4)")
    parser.add_argument("--boot", type=int, default=2000, help="сколько раз пересобирать выборку для интервала")
    parser.add_argument("--csv", default="", help="куда выписать исход каждого снимка (необязательно)")
    args = parser.parse_args(argv)

    if args.max_base < 2:
        print("--max-base должен быть не меньше 2: иначе сравнивать нечего", file=sys.stderr)
        return 2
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
        total_products = db.execute("select count(*) from products where status != 'archived'").fetchone()[0]
    finally:
        db.close()

    need = args.max_base + 1
    deep = {pid: photos for pid, photos in by_product.items() if len(photos) >= need}
    shallow = {pid: photos for pid, photos in by_product.items() if photos and len(photos) < need}
    check: list[Photo] = [photo for pid in sorted(deep) for photo in deep[pid][args.max_base:]]
    if not check:
        print(f"Нечего проверять: нет товаров, у которых фото хотя бы {need}", file=sys.stderr)
        return 2

    spread = Counter(len(photos) for photos in by_product.values())
    print(f"Версия модели: {version}")
    print(f"Товаров с фото: {len(by_product)}; эталонных фото всего: {sum(len(v) for v in by_product.values())}")
    print("Сколько фото у товаров: " + ", ".join(f"{n} фото — {spread[n]}" for n in sorted(spread)))
    print(f"Проверочных снимков: {len(check)} у {len(deep)} товаров (это фото после {args.max_base}-го; в каталог они не "
          f"попадают ни при одном k). Остальные {len(shallow)} товаров всегда в каталоге целиком — соперники в поиске.")
    print(f"Порог «узнан»: {settings.matcher.match_threshold}; «не узнал»: {settings.matcher.unknown_threshold}; "
          f"запас: {settings.matcher.margin_threshold}; двойник: {settings.matcher.twin_threshold}\n")

    runs: dict[int, list[tuple[str, str]]] = {k: run_for(k, deep, shallow, check, settings) for k in range(1, args.max_base + 1)}
    width = max(len(o) for o in ORDER)
    head = " | ".join(f"{'k=' + str(k):>14}" for k in sorted(runs))
    print(f"{'исход':<{width}} | {head}")
    print("-" * (width + 3 + 17 * len(runs)))
    for outcome in ORDER:
        cells = []
        for k in sorted(runs):
            n = sum(1 for _, o in runs[k] if o == outcome)
            cells.append(f"{n:>5} ({share(runs[k], outcome):>5.1f} %)")
        print(f"{outcome:<{width}} | " + " | ".join(cells))

    print()
    for k in sorted(runs):
        first = share(runs[k], OK) + share(runs[k], MAYBE_FIRST)
        print(f"Верный товар на первом месте (узнан + «похоже, верный первым») при {k} фото: {first:.1f} %")
    print(f"\nПрибавка «{OK}» от каждого следующего фото (95-процентный интервал по товарам):")
    for k in range(1, args.max_base):
        low, high = bootstrap_gain(runs[k], runs[k + 1], OK, args.boot)
        gain = share(runs[k + 1], OK) - share(runs[k], OK)
        verdict = "заметна" if low > 0 else "в пределах разброса"
        print(f"  {k} фото -> {k + 1}: {gain:+.1f} процентных пункта, [{low:+.1f}; {high:+.1f}] — {verdict}")
    print(f"\nИзменение «{WRONG}» от каждого следующего фото:")
    for k in range(1, args.max_base):
        low, high = bootstrap_gain(runs[k], runs[k + 1], WRONG, args.boot)
        gain = share(runs[k + 1], WRONG) - share(runs[k], WRONG)
        print(f"  {k} фото -> {k + 1}: {gain:+.1f} процентных пункта, [{low:+.1f}; {high:+.1f}]")

    if args.csv:
        out = Path(args.csv)
        out.parent.mkdir(parents=True, exist_ok=True)
        with open(out, "w", encoding="utf-8", newline="") as fh:
            fh.write("image_id,product_id," + ",".join(f"k{k}" for k in sorted(runs)) + "\n")
            for i, photo in enumerate(check):
                fh.write(f"{photo.image_id},{photo.product_id}," + ",".join(runs[k][i][1] for k in sorted(runs)) + "\n")
        print(f"\nПоштучно: {out}")

    counted: dict[int, int] = defaultdict(int)
    for photos in by_product.values():
        counted[min(len(photos), 3)] += 1
    counted[0] = total_products - len(by_product)        # товары без ни одного активного эталонного фото
    print(f"\nДля подсказки «мало фото» на странице «Товары» (товаров в каталоге: {total_products}): "
          f"0 фото — {counted[0]}, 1 — {counted[1]}, 2 — {counted[2]}, 3 и больше — {counted[3]}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
