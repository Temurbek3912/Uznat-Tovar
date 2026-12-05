"""
Плохие фото в каталоге — замер «до» и «после» их удаления (этап 3 плана 2026-11-28).

Зачем. В каталоге фото из открытой базы (Open Food Facts). Среди них есть обратные стороны (состав, таблица калорий,
штрихкод крупно) и вскрытые товары (початая пачка, пустая бутылка). Вопрос один: если убрать такие фото из эталонов,
станет ли программа узнавать товар лучше? Ответ нельзя придумать — он замеряется здесь.

Как считается (без моделей и без чтения фото: векторы уже посчитаны и лежат в кэше базы image_embeddings).

  * Рабочая база открывается ТОЛЬКО НА ЧТЕНИЕ (mode=ro). Ни база, ни каталог, ни индекс не меняются.
  * У каждого товара активные эталонные фото выстраиваются в твёрдом порядке (created_at, id).
  * «Глубокие» товары — у которых фото хотя бы --base + 1. Всё, что у них после --base-го фото, — ПРОВЕРОЧНЫЕ снимки.
    В каталог они не попадают ни в прогоне «до», ни в прогоне «после», поэтому числа сравнимы напрямую.
  * Каталог «до»: у «глубоких» товаров первые --base фото, у остальных — все их фото (соперники в поиске).
  * Каталог «после»: тот же каталог минус плохие фото из --bad. ЖЕЛЕЗНОЕ ПРАВИЛО: у товара всегда остаётся хотя бы одно
    фото — иначе по виду он перестанет узнаваться совсем, и замер это покажет как улучшение, хотя стало хуже.
  * Решение «узнан / похоже / не узнал» принимает ТА ЖЕ ProductMatcher.decide с теми же порогами из config.yaml, что и в
    работающей программе. Правило двойника и правило запаса тоже работают.
  * Разброс (95-процентный интервал) считается ПО ТОВАРАМ: снимки одного товара не независимы.

Запуск:

    .venv/Scripts/python.exe -m ml.benchmark_bad_photos --bad docs/catalog_cleanup/bad_photos_2026-12-05.csv
    .venv/Scripts/python.exe -m ml.benchmark_bad_photos --bad <файл> --base 4 --boot 2000 --csv D:\\...\\поштучно.csv
"""
from __future__ import annotations

import argparse
import csv
import sqlite3
import sys
from collections import Counter, defaultdict
from pathlib import Path

from app.core.config import get_settings
from ml.benchmark_photo_coverage import outcome_of
from ml.benchmark_seller_learning import (
    MAYBE_FIRST,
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

REMOVE_DECISIONS = {"delete", "deactivate", "remove", "убрать", "удалить"}


def read_bad(path: Path) -> tuple[set[str], dict[str, str]]:
    """(id плохих фото, id -> сторона кадра). Строка считается плохой, если столбца decision нет
    или в нём стоит одно из REMOVE_DECISIONS."""
    bad: set[str] = set()
    side: dict[str, str] = {}
    with path.open(encoding="utf-8", newline="") as fh:
        reader = csv.DictReader(fh)
        has_decision = "decision" in (reader.fieldnames or ())
        for row in reader:
            image_id = (row.get("image_id") or "").strip()
            if not image_id:
                continue
            if row.get("side"):
                side[image_id] = row["side"].strip()
            if not has_decision or (row.get("decision") or "").strip().lower() in REMOVE_DECISIONS:
                bad.add(image_id)
    return bad, side


def catalog_after(base: dict[str, list[Photo]], bad: set[str]) -> tuple[dict[str, list[Photo]], int, int]:
    """Каталог без плохих фото. Возвращает (каталог, сколько фото убрано, у скольких товаров пришлось оставить
    последнее плохое фото)."""
    out: dict[str, list[Photo]] = {}
    removed = 0
    kept_last = 0
    for product_id, photos in base.items():
        good = [p for p in photos if p.image_id not in bad]
        if not good:
            good = photos[:1]                      # железное правило: без фото товар не узнать совсем
            kept_last += 1
        removed += len(photos) - len(good)
        out[product_id] = good
    return out, removed, kept_last


def table(before: list[tuple[str, str]], after: list[tuple[str, str]]) -> None:
    width = max(len(o) for o in ORDER)
    print(f"{'исход':<{width}} | {'до':>15} | {'после':>15}")
    print("-" * (width + 38))
    for outcome in ORDER:
        n_b = sum(1 for _, o in before if o == outcome)
        n_a = sum(1 for _, o in after if o == outcome)
        print(f"{outcome:<{width}} | {n_b:>5} ({share(before, outcome):>5.1f} %) | {n_a:>5} ({share(after, outcome):>5.1f} %)")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Плохие фото каталога: замер «до» и «после» удаления")
    parser.add_argument("--db", default="data/lite/shop.db", help="рабочая база (открывается ТОЛЬКО на чтение)")
    parser.add_argument("--index-ids", default="data/lite/index/catalog.faiss.ids.json", help="список id рабочего индекса")
    parser.add_argument("--bad", required=True, help="CSV с плохими фото (столбец image_id, необязательно decision и side)")
    parser.add_argument("--base", type=int, default=4, help="сколько первых фото «глубокого» товара считать каталогом")
    parser.add_argument("--boot", type=int, default=2000, help="сколько раз пересобирать выборку для интервала")
    parser.add_argument("--csv", default="", help="куда выписать исход каждого снимка (необязательно)")
    args = parser.parse_args(argv)

    if args.base < 1:
        print("--base должен быть не меньше 1", file=sys.stderr)
        return 2
    bad_path = Path(args.bad)
    if not bad_path.is_file():
        print(f"Нет файла со списком плохих фото: {bad_path}", file=sys.stderr)
        return 2
    bad, side_of = read_bad(bad_path)
    if not bad:
        print(f"В {bad_path} нет ни одной строки к удалению — сравнивать нечего", file=sys.stderr)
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
    finally:
        db.close()

    need = args.base + 1
    deep = {pid: photos for pid, photos in by_product.items() if len(photos) >= need}
    shallow = {pid: photos for pid, photos in by_product.items() if photos and len(photos) < need}
    check: list[Photo] = [photo for pid in sorted(deep) for photo in deep[pid][args.base:]]
    if not check:
        print(f"Нечего проверять: нет товаров, у которых фото хотя бы {need}", file=sys.stderr)
        return 2

    base_catalog: dict[str, list[Photo]] = {pid: photos[:args.base] for pid, photos in deep.items()}
    base_catalog.update(shallow)
    after_catalog, removed, kept_last = catalog_after(base_catalog, bad)

    in_catalog = sum(len(v) for v in base_catalog.values())
    print(f"Версия модели: {version}")
    print(f"Товаров с фото: {len(by_product)}; эталонных фото всего: {sum(len(v) for v in by_product.values())}")
    print(f"В каталоге замера: {in_catalog} фото у {len(base_catalog)} товаров "
          f"(у «глубоких» первые {args.base}, у остальных все).")
    print(f"Проверочных снимков: {len(check)} у {len(deep)} товаров — это фото после {args.base}-го; "
          f"в каталог они не попадают ни в одном прогоне.")
    print(f"Помечено плохими: {len(bad)} фото; из каталога замера убрано {removed}; "
          f"у {kept_last} товаров пришлось оставить последнее плохое фото (иначе товар не узнать совсем).")
    print(f"Порог «узнан»: {settings.matcher.match_threshold}; «не узнал»: {settings.matcher.unknown_threshold}; "
          f"запас: {settings.matcher.margin_threshold}; двойник: {settings.matcher.twin_threshold}\n")

    matcher_before = build_matcher(base_catalog, settings)
    matcher_after = build_matcher(after_catalog, settings)
    before = [(photo.product_id, outcome_of(matcher_before, photo)) for photo in check]
    after = [(photo.product_id, outcome_of(matcher_after, photo)) for photo in check]

    table(before, after)
    print()
    for outcome in (OK, WRONG):
        low, high = bootstrap_gain(before, after, outcome, args.boot)
        gain = share(after, outcome) - share(before, outcome)
        verdict = "заметно" if low > 0 or high < 0 else "в пределах разброса"
        print(f"«{outcome}»: {gain:+.1f} процентного пункта, [{low:+.1f}; {high:+.1f}] — {verdict}")
    first_b = share(before, OK) + share(before, MAYBE_FIRST)
    first_a = share(after, OK) + share(after, MAYBE_FIRST)
    print(f"Верный товар на первом месте (узнан + «похоже, верный первым»): {first_b:.1f} % -> {first_a:.1f} %")

    if side_of:
        print("\nОтдельно по тому, что на самом ПРОВЕРОЧНОМ снимке:")
        groups: dict[str, list[int]] = defaultdict(list)
        for i, photo in enumerate(check):
            groups[side_of.get(photo.image_id, "неизвестно")].append(i)
        for name in sorted(groups):
            idx = groups[name]
            b = [before[i] for i in idx]
            a = [after[i] for i in idx]
            print(f"  {name}: снимков {len(idx)}; «{OK}» {share(b, OK):.1f} % -> {share(a, OK):.1f} %; "
                  f"«{WRONG}» {share(b, WRONG):.1f} % -> {share(a, WRONG):.1f} %")

    spread = Counter(len(v) for v in after_catalog.values())
    print("\nСколько фото остаётся у товара в каталоге замера после уборки: "
          + ", ".join(f"{n} — {spread[n]}" for n in sorted(spread)))

    if args.csv:
        out = Path(args.csv)
        out.parent.mkdir(parents=True, exist_ok=True)
        with out.open("w", encoding="utf-8", newline="") as fh:
            writer = csv.writer(fh)
            writer.writerow(["image_id", "product_id", "side", "до", "после"])
            for i, photo in enumerate(check):
                writer.writerow([photo.image_id, photo.product_id, side_of.get(photo.image_id, ""),
                                 before[i][1], after[i][1]])
        print(f"\nПоштучно: {out}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
