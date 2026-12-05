"""
Точность на НАСТОЯЩИХ снимках из магазина (этап 3, пункт 1 плана docs/IMPROVEMENT_PLAN_2026-11-28.md).

    python -m ml.benchmark_shop_photos --razbor D:\\snimki-magazina-2026-11-23\\razbor
    python -m ml.benchmark_shop_photos --razbor D:\\snimki-magazina-2026-11-23\\razbor --csv data/benchmark/shop_photos.csv

Что это. Все прежние замеры шли на фото каталога (они из открытой базы в интернете). Здесь впервые проверяется то,
что будет у покупателя: кадры, снятые телефоном в магазине — товар в руке и на полке, блики, наклон, чужие товары
рядом в кадре. Разметку («на каком кадре какой товар») готовит scripts/label_shop_photos.py, человек её сверяет глазами.

Как считается.

  * Рабочая база открывается ТОЛЬКО НА ЧТЕНИЕ (mode=ro). Ни база, ни каталог, ни индекс не меняются.
  * Каталог поиска — ВСЕ активные эталонные фото всех товаров, как в работающей программе (векторы уже посчитаны и
    лежат в кэше базы image_embeddings). Снимки магазина в каталог не добавляются: на них никто не учился.
  * Отпечатки снимков магазина взяты из vectors.npz — их посчитала ТА ЖЕ модель, что собрала рабочий индекс.
    Версии сверяются; разошлись — замер останавливается.
  * Решение «узнан / похоже / не узнал» принимает ТА ЖЕ ProductMatcher.decide с теми же порогами из config.yaml,
    что и работающая программа. Правило двойника и правило запаса тоже работают.
  * Исходы — словами владельца: узнан верно / уверенная ошибка / похоже, верный первым / похоже, верный в списке /
    похоже, верного нет / не узнал.
  * У каждой доли — 95-процентный интервал ПО ТОВАРАМ (все кадры товара берутся вместе: кадры одного товара не
    независимы). Там, где ошибок ноль, верхняя граница берётся не ниже точной «правила трёх» (≈ 3/n).
  * «Чужие» товары (которых в каталоге нет) считаются ОТДЕЛЬНО: для них верный ответ — «не узнал», а «узнан» —
    это уверенная ошибка (программа выдала чужой товар за свой).
"""
from __future__ import annotations

import argparse
import csv
import random
import sqlite3
import sys
from collections import defaultdict
from pathlib import Path

import numpy as np

from app.core.config import get_settings
from ml.benchmark_seller_learning import (MAYBE_FIRST, MAYBE_LIST, MAYBE_MISS, NOT_FOUND, OK, ORDER, WRONG, Photo,
                                          build_matcher, judge, live_version, load_photos, share)

YES = {"да", "yes", "1", "true", "y", "+"}
# «чужой» товар: верный ответ — отказ
FOREIGN_HONEST = "честно не узнал"
FOREIGN_MAYBE = "похоже (показал список)"
FOREIGN_WRONG = "выдал чужой товар за свой"
FOREIGN_ORDER = (FOREIGN_HONEST, FOREIGN_MAYBE, FOREIGN_WRONG)


def is_yes(text: str) -> bool:
    return str(text).strip().lower() in YES


def read_labels(razbor: Path) -> tuple[dict[str, str], dict[str, bool], dict[str, str]]:
    """labels.csv (товар на группу кадров) + photos.csv (кадр -> группа кадров) ->
    (кадр -> товар каталога, кадр -> «чужой», кадр -> ключ группы). Кадры без решения человека пропускаются."""
    labels_path, photos_path = razbor / "labels.csv", razbor / "photos.csv"
    for path in (labels_path, photos_path):
        if not path.is_file():
            raise SystemExit(f"Нет разметки: {path} (сделайте её: python -m scripts.label_shop_photos ...)")
    with labels_path.open(encoding="utf-8", newline="") as fh:
        labels = {r["product_key"]: r for r in csv.DictReader(fh)}
    product_of: dict[str, str] = {}
    foreign_of: dict[str, bool] = {}
    key_of: dict[str, str] = {}
    with photos_path.open(encoding="utf-8", newline="") as fh:
        for row in csv.DictReader(fh):
            label = labels.get(row["product_key"])
            if label is None:
                continue
            key_of[row["file"]] = row["product_key"]
            if is_yes(label.get("foreign", "")):
                foreign_of[row["file"]] = True
            elif (label.get("product_id") or "").strip():
                product_of[row["file"]] = label["product_id"].strip()
    return product_of, foreign_of, key_of


def read_etalony(path: Path) -> set[str]:
    """CSV с колонкой file — кадры, которые УЖЕ лежат в каталоге как эталонные фото. Их нельзя считать:
    программа сравнивала бы кадр сам с собой. Замер их пропускает."""
    if not path.is_file():
        raise SystemExit(f"Нет списка эталонных кадров: {path}")
    with path.open(encoding="utf-8-sig", newline="") as fh:
        reader = csv.DictReader(fh)
        if not reader.fieldnames or "file" not in reader.fieldnames:
            raise SystemExit(f"В {path} нет колонки «file»")
        return {row["file"].strip() for row in reader if (row.get("file") or "").strip()}


def read_shop_vectors(razbor: Path) -> tuple[list[str], np.ndarray, str]:
    path = razbor / "vectors.npz"
    if not path.is_file():
        raise SystemExit(f"Нет отпечатков снимков: {path} (python -m scripts.label_shop_photos embed ...)")
    data = np.load(path, allow_pickle=False)
    return [str(f) for f in data["files"]], data["vectors"].astype(np.float32), str(data["model_version"][0])


def bootstrap_share(results: list[tuple[str, str]], outcome: str, draws: int,
                    seed: int = 20261205) -> tuple[float, float]:
    """95-процентный интервал ДОЛИ исхода, выборка пересобирается ПО ТОВАРАМ (кадры товара берутся вместе).
    Ошибок ноль — верхняя граница не ниже «правила трёх» (1 − 0,05^(1/n) ≈ 3/n): нечестно писать «от 0 до 0»."""
    by_product: dict[str, list[bool]] = defaultdict(list)
    for product, got in results:
        by_product[product].append(got == outcome)
    products = list(by_product)
    if not products:
        return 0.0, 0.0
    rng = random.Random(seed)
    shares = []
    for _ in range(draws):
        picked = [by_product[products[rng.randrange(len(products))]] for _ in products]
        flat = [hit for group in picked for hit in group]
        if flat:
            shares.append(100.0 * sum(flat) / len(flat))
    if not shares:
        return 0.0, 0.0
    shares.sort()
    low = shares[int(0.025 * len(shares))]
    high = shares[min(len(shares) - 1, int(0.975 * len(shares)))]
    hits = sum(1 for _, got in results if got == outcome)
    if hits == 0:
        high = max(high, 100.0 * (1.0 - 0.05 ** (1.0 / len(results))))
    return low, high


def table(title: str, results: list[tuple[str, str]], order: tuple[str, ...], draws: int) -> None:
    width = max(len(o) for o in order)
    print(f"\n{title} (кадров {len(results)}, товаров {len({p for p, _ in results})})")
    print(f"{'исход':<{width}} | {'кадров':>6} | {'доля':>7} | {'95 % по товарам':>17}")
    print("-" * (width + 40))
    for outcome in order:
        count = sum(1 for _, got in results if got == outcome)
        low, high = bootstrap_share(results, outcome, draws)
        print(f"{outcome:<{width}} | {count:>6} | {share(results, outcome):>6.1f} % | "
              f"[{low:>6.1f}; {high:>6.1f}] %")


def judge_foreign(matcher, vector: np.ndarray) -> str:
    """«Чужой» товар: верный ответ — отказ. «Похоже» не ошибка (программа показывает список и спрашивает человека),
    а «узнан» — ошибка: чужой товар выдан за свой."""
    from app.core.schemas import DetectionStatus  # noqa: PLC0415
    decision = matcher.decide(matcher.rank(vector))
    if decision.status == DetectionStatus.MATCHED:
        return FOREIGN_WRONG
    if decision.status == DetectionStatus.UNKNOWN:
        return FOREIGN_HONEST
    return FOREIGN_MAYBE


def main(argv: list[str] | None = None) -> int:
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(errors="replace")
        except (AttributeError, ValueError):
            pass
    ap = argparse.ArgumentParser(description="Точность на снимках из магазина")
    ap.add_argument("--razbor", required=True, help="папка разметки (vectors.npz, photos.csv, labels.csv)")
    ap.add_argument("--db", default="data/lite/shop.db", help="рабочая база (открывается ТОЛЬКО на чтение)")
    ap.add_argument("--index-ids", default="data/lite/index/catalog.faiss.ids.json", help="паспорт рабочего индекса")
    ap.add_argument("--boot", type=int, default=2000, help="сколько раз пересобирать выборку для интервала")
    ap.add_argument("--csv", default="", help="куда выписать исход каждого кадра (необязательно)")
    ap.add_argument("--etalony", default="",
                    help="CSV с колонкой file: кадры, уже лежащие в каталоге эталонами — они из замера исключаются")
    ap.add_argument("--allow-other-model", action="store_true",
                    help="не останавливаться, если отпечатки снимков считала другая версия модели (нечестно)")
    args = ap.parse_args(argv)

    razbor = Path(args.razbor)
    etalony = read_etalony(Path(args.etalony)) if args.etalony else set()
    product_of, foreign_of, key_of = read_labels(razbor)
    files, vectors, shop_version = read_shop_vectors(razbor)
    index_of = {f: i for i, f in enumerate(files)}

    settings = get_settings()
    db_path = Path(args.db).resolve()
    if not db_path.is_file():
        print(f"Базы нет: {db_path}", file=sys.stderr)
        return 2
    db = sqlite3.connect(f"file:{db_path.as_posix()}?mode=ro", uri=True)
    try:
        version = live_version(db, Path(args.index_ids))
        dim_row = db.execute("select dim from image_embeddings where model_version = ? limit 1", (version,)).fetchone()
        if dim_row is None:
            print(f"Для версии модели {version} векторов в кэше нет", file=sys.stderr)
            return 2
        catalog = load_photos(db, version, int(dim_row[0]))
        names = {pid: nm for pid, nm in db.execute("select id, name from products")}
    finally:
        db.close()
    if shop_version != version and not args.allow_other_model:
        print(f"Отпечатки снимков магазина считала модель {shop_version}, а рабочий индекс собран моделью {version}. "
              f"Пересчитайте: python -m scripts.label_shop_photos embed ... (или --allow-other-model)", file=sys.stderr)
        return 2

    matcher = build_matcher(catalog, settings)
    known: list[tuple[str, str]] = []
    alien: list[tuple[str, str]] = []
    rows: list[dict] = []
    missing_products: set[str] = set()
    for file in files:
        if file in etalony:                       # кадр сам лежит в каталоге: считать его — обманывать себя
            continue
        vector = vectors[index_of[file]]
        if file in foreign_of:
            outcome = judge_foreign(matcher, vector)
            alien.append((key_of[file], outcome))
            rows.append({"file": file, "product_key": key_of[file], "product_id": "", "foreign": "да",
                         "outcome": outcome})
            continue
        product_id = product_of.get(file)
        if not product_id:
            continue
        if product_id not in catalog:
            missing_products.add(product_id)
            continue
        outcome, _teachable = judge(matcher, Photo(file, product_id, vector))
        known.append((product_id, outcome))
        rows.append({"file": file, "product_key": key_of[file], "product_id": product_id, "foreign": "нет",
                     "outcome": outcome})

    print(f"Версия модели: {version}")
    print(f"Каталог поиска: товаров {len(catalog)}, эталонных фото {sum(len(v) for v in catalog.values())}")
    skipped_etalony = sum(1 for f in files if f in etalony)
    print(f"Снимков магазина: {len(files)}; размечено товаром каталога {len(known)}, «чужих» {len(alien)}, "
          f"без разметки {len(files) - len(known) - len(alien) - skipped_etalony}")
    if skipped_etalony:
        print(f"Из замера исключено {skipped_etalony} кадров: они лежат в каталоге как эталонные фото")
    print(f"Порог «узнан»: {settings.matcher.match_threshold}; «не узнал»: {settings.matcher.unknown_threshold}; "
          f"запас: {settings.matcher.margin_threshold}; двойник: {settings.matcher.twin_threshold}")
    if missing_products:
        print(f"ВНИМАНИЕ: у {len(missing_products)} размеченных товаров нет эталонных фото с вектором — кадры "
              f"пропущены: {', '.join(sorted(missing_products)[:5])}")
    if not known and not alien:
        print("Нечего считать: в разметке нет ни одного решённого кадра", file=sys.stderr)
        return 2

    if known:
        table("ТОВАРЫ ИЗ КАТАЛОГА", known, ORDER, args.boot)
        good = share(known, OK)
        maybe_ok = share(known, MAYBE_FIRST) + share(known, MAYBE_LIST)
        print(f"\nУзнан верно сразу: {good:.1f} %. Ещё {maybe_ok:.1f} % — «похоже», и верный товар есть в списке, "
              f"который программа показывает человеку.")
        print(f"Не нашёл вовсе: {share(known, NOT_FOUND):.1f} %; показал список без верного товара: "
              f"{share(known, MAYBE_MISS):.1f} %; уверенная ошибка: {share(known, WRONG):.1f} %.")
    if alien:
        table("«ЧУЖИЕ» ТОВАРЫ (в каталоге их нет)", alien, FOREIGN_ORDER, args.boot)

    if args.csv:
        out = Path(args.csv)
        out.parent.mkdir(parents=True, exist_ok=True)
        with out.open("w", encoding="utf-8", newline="") as fh:
            w = csv.DictWriter(fh, fieldnames=("file", "product_key", "product_id", "product_name", "foreign",
                                               "outcome"), lineterminator="\n")
            w.writeheader()
            for r in rows:
                w.writerow({**r, "product_name": names.get(r["product_id"], "")})
        print(f"\nПоштучно: {out}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
