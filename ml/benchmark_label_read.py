"""
Замер: как часто программа читает размер с надписи на упаковке (0,5 л или 1,5 л) — и не ошибается ли.

    .venv/Scripts/python.exe -m ml.benchmark_label_read --url http://127.0.0.1:8096/v1
    .venv/Scripts/python.exe -m ml.benchmark_label_read --url ... --way bigger     # только один способ

Набор берётся из рабочего каталога (только ЧТЕНИЕ, `mode=ro`): фото тех товаров, у которых в каталоге есть **другой размер
того же товара** (app/services/product_size.size_variants) и у которых размер есть в названии — то есть ровно те кадры, на
которых в программе включается проверка размера (`routes_catalog._check_size`). Верный ответ — размер из названия товара в
каталоге владельца. Варианты для вопроса собираются так же, как в программе (`_size_by_question`).

Способы (`--way`):
  * `now`    — как сейчас: `product_namer.read_size` (маленький кадр увеличивается до 896 px — VISION_MAX_SIDE);
  * `small`  — как было до 04.12.2026: кадр уходит модели как есть, маленький не увеличивается;
  * `lower`  — модели уходит только нижняя часть кадра (там обычно напечатан вес или объём), увеличенная до 896 px;
  * `wide`   — кадр уходит модели крупнее обычного (`--wide`, по умолчанию 1344 px вместо 896): проверка для настоящих
               снимков с телефона, которые и так больше 896.

Набор `--set folder` — большие настоящие фото из папки замеров (`--dir data/benchmark/kinds --manifest .../manifest.csv`):
верный ответ берётся из названия товара в manifest.csv, варианты придуманы (см. `made_up_options`).

Считается: прочитано верно / прочитано неверно (это ошибка в цене — её быть не должно) / не прочитано, и сколько секунд
уходит на кадр. База и каталог не меняются; кадр уходит только на адрес модели (по умолчанию 127.0.0.1).
"""
from __future__ import annotations

import argparse
import io
import sqlite3
import time
from collections import Counter
from pathlib import Path

WAYS = ("small", "now", "wide", "lower")


def catalog_rows(db: Path) -> tuple[list[dict], dict[str, list[str]]]:
    """Товары и пути к их действующим фото из рабочей базы (только чтение)."""
    con = sqlite3.connect(f"file:{db.as_posix()}?mode=ro", uri=True)
    try:
        products = [{"id": pid, "name": name or "", "brand": brand or ""}
                    for pid, name, brand, status in con.execute(
                        "select id, name, coalesce(brand, ''), status from products")
                    if status == "active"]
        photos: dict[str, list[str]] = {}
        for pid, path, active in con.execute("select product_id, storage_path, is_active from product_images"):
            if active:
                photos.setdefault(pid, []).append(path)
    finally:
        con.close()
    return products, photos


def size_sets(products: list[dict]) -> list[tuple[dict, list[dict]]]:
    """Товары, у которых в каталоге есть другой размер того же товара -> (товар, все размеры этого товара)."""
    from app.services.product_size import size_variants     # noqa: PLC0415
    out = []
    for p in products:
        variants = size_variants(p, [q for q in products if q["id"] != p["id"]])
        if variants:
            out.append((p, [p, *variants]))
    return out


def made_up_options(product: dict) -> list[str]:
    """Набор «как будто в каталоге три размера»: половина, настоящий размер и двойной («0,25 л / 0,5 л / 1 л»).

    Настоящих пар размеров в каталоге всего 55 фото — мало, чтобы увидеть ошибки. Здесь варианты придуманы, но проверка
    честная: верный ответ — размер из названия товара, выбор наугад даёт 1 из 3, и видно, выдумывает ли модель размер.
    Для обоих способов набор один и тот же."""
    from app.services.product_size import size_label, size_of     # noqa: PLC0415
    size = size_of(product.get("name", ""))
    if size is None:
        return []
    unit, value = size
    return [size_label((unit, round(value / 2, 4))), size_label(size), size_label((unit, round(value * 2, 4)))]


def options_for(sizes: list[dict]) -> list[str]:
    """Подписи размеров для вопроса — как в routes_catalog._size_by_question."""
    from app.services.product_size import size_label, size_of     # noqa: PLC0415
    labels: list[str] = []
    for c in sizes:
        size = size_of(c.get("name", ""))
        if size is not None and size_label(size) not in labels:
            labels.append(size_label(size))
    return labels


def read_jpeg(path: Path) -> bytes:
    """Фото с диска -> JPEG так, как его получает программа: повёрнуто по EXIF (load_rgb), как кадр покупателя."""
    from PIL import Image     # noqa: PLC0415

    from app.pipeline.imageio import load_rgb     # noqa: PLC0415
    out = io.BytesIO()
    Image.fromarray(load_rgb(path)).save(out, format="JPEG", quality=95)
    return out.getvalue()


def enlarge(jpeg: bytes, side: int) -> bytes:
    """Маленькое фото -> увеличенное до `side` по длинной стороне (качество Ланцоша). Большое — как есть."""
    from PIL import Image     # noqa: PLC0415
    with Image.open(io.BytesIO(jpeg)) as im:     # exif-ok: фото уже повёрнуто по EXIF (read_jpeg)
        im = im.convert("RGB")
        if max(im.size) >= side:
            return jpeg
        k = side / max(im.size)
        im = im.resize((round(im.width * k), round(im.height * k)), Image.LANCZOS)
        out = io.BytesIO()
        im.save(out, format="JPEG", quality=92)
        return out.getvalue()


def folder_rows(folder: Path, manifest: Path) -> list[tuple[dict, list[str], Path]]:
    """Большие настоящие фото из папки замеров: верный размер — из названия в manifest.csv, варианты придуманы."""
    import csv     # noqa: PLC0415
    from app.services.product_size import size_label, size_of     # noqa: PLC0415
    out = []
    with manifest.open(encoding="utf-8-sig", newline="") as f:
        for row in csv.DictReader(f):
            product = {"id": row.get("file", ""), "name": row.get("name", "") or "", "brand": ""}
            truth, options = size_of(product["name"]), made_up_options(product)
            path = folder / row.get("file", "")
            if truth is not None and len(options) > 1 and size_label(truth) in options and path.is_file():
                out.append((product, options, path))
    return out


def lower_part(jpeg: bytes, share: float = 0.6) -> bytes:
    """Нижняя часть кадра: вес и объём чаще всего напечатаны внизу этикетки. Увеличивается до того же 896 px."""
    from PIL import Image     # noqa: PLC0415
    with Image.open(io.BytesIO(jpeg)) as im:     # exif-ok: фото уже повёрнуто по EXIF (read_jpeg)
        im = im.convert("RGB")
        im = im.crop((0, round(im.height * (1 - share)), im.width, im.height))
        out = io.BytesIO()
        im.save(out, format="JPEG", quality=92)
        return out.getvalue()


def settings_for(url: str, model: str, timeout: float):
    from types import SimpleNamespace     # noqa: PLC0415
    return SimpleNamespace(naming_enabled=True, naming_size_question=True, naming_vision_url=url,
                           naming_vision_model=model, naming_vision_timeout_seconds=timeout)


def run(set_rows: list[tuple[dict, list[str], Path]], way: str, settings, side: int,
        wide: int) -> tuple[Counter, float, list[str]]:
    from app.services import product_namer     # noqa: PLC0415
    from app.services.product_size import same_size, size_of     # noqa: PLC0415
    tally: Counter = Counter()
    marks: list[str] = []
    spent = 0.0
    was = product_namer._shrink_jpeg
    if way == "wide":        # VISION_MAX_SIDE подставлен в _shrink_jpeg как значение по умолчанию — меняем саму функцию
        product_namer._shrink_jpeg = lambda jpeg, max_side=wide, grow=True: was(jpeg, max_side, grow)
    elif way == "small":     # как было: без увеличения маленького кадра
        product_namer._shrink_jpeg = lambda jpeg, max_side=product_namer.VISION_MAX_SIDE, grow=False: was(jpeg, max_side, False)
    try:
        return _loop(set_rows, way, settings, side, tally, marks, spent, product_namer, same_size, size_of)
    finally:
        product_namer._shrink_jpeg = was


def _loop(set_rows, way, settings, side, tally, marks, spent, product_namer, same_size, size_of):
    for product, options, path in set_rows:
        jpeg = read_jpeg(path)
        if way == "lower":
            jpeg = enlarge(lower_part(jpeg), side)
        product_namer._label_pause_until = 0.0        # замер: каждая проверка сама по себе, без минутной паузы
        start = time.monotonic()
        answer = product_namer.read_size(jpeg, options, settings)
        spent += time.monotonic() - start
        truth = size_of(product["name"])
        if answer is None:
            mark = "не прочитано"
        elif same_size(size_of(answer), truth):
            mark = "верно"
        else:
            mark = "неверно"
            print(f"    ошибка: {product['name']} -> «{answer}» (варианты: {' / '.join(options)})")
        tally[mark] += 1
        marks.append(mark)
    return tally, spent, marks


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--db", default="data/lite/shop.db", help="рабочая база (открывается только на чтение)")
    ap.add_argument("--photos", default="data/lite", help="папка, в которой лежат фото (storage_path от неё)")
    ap.add_argument("--url", default="", help="адрес модели «зрение + текст»; по умолчанию — из config.yaml")
    ap.add_argument("--model", default="", help="имя модели; по умолчанию — из config.yaml")
    ap.add_argument("--timeout", type=float, default=6.0, help="сколько ждать модель (как в программе)")
    ap.add_argument("--side", type=int, default=896, help="до какого размера увеличивать кадр у способа bigger")
    ap.add_argument("--way", action="append", choices=WAYS, help="какие способы считать (по умолчанию все)")
    ap.add_argument("--wide", type=int, default=1344, help="до какого размера уменьшать кадр у способа wide")
    ap.add_argument("--set", default="catalog", choices=("catalog", "synthetic", "folder"),
                    help="catalog — настоящие пары размеров из каталога; synthetic — придуманные варианты (больше фото); "
                         "folder — большие фото из папки замеров (--dir, --manifest)")
    ap.add_argument("--dir", default="", help="папка с фото для --set folder")
    ap.add_argument("--manifest", default="", help="manifest.csv (колонки file, name) для --set folder")
    a = ap.parse_args()

    from app.core.config import get_settings     # noqa: PLC0415
    from app.services.product_size import size_label, size_of     # noqa: PLC0415
    cfg = get_settings()
    settings = settings_for(a.url or cfg.naming_vision_url, a.model or cfg.naming_vision_model, a.timeout)
    root = Path(a.photos)
    if a.set == "folder":
        rows = folder_rows(Path(a.dir), Path(a.manifest or Path(a.dir) / "manifest.csv"))
        products, photos, pairs = [], {}, []
    else:
        rows = []
        products, photos = catalog_rows(Path(a.db))
    if a.set == "folder":
        pairs = []
    elif a.set == "catalog":
        pairs = [(p, options_for(sizes)) for p, sizes in size_sets(products)]
    else:
        pairs = [(p, made_up_options(p)) for p in products]
    for product, options in pairs:
        truth = size_of(product["name"])
        if truth is None or len(options) < 2 or size_label(truth) not in options:
            continue                                  # размера в названии нет — верного ответа не знаем
        for rel in sorted(photos.get(product["id"], [])):
            path = root / rel
            if path.is_file():
                rows.append((product, options, path))
    print(f"Набор «{a.set}»: товаров {len({p['id'] for p, _, _ in rows})}, фото {len(rows)}")
    ways = a.way or list(WAYS)
    done: dict[str, list[str]] = {}
    for way in ways:
        tally, spent, marks = run(rows, way, settings, a.side, a.wide)
        done[way] = marks
        total = max(sum(tally.values()), 1)
        print(f"  {way}: " + ", ".join(f"{k} {v} ({v * 100 // total} %)" for k, v in
                                       (("верно", tally["верно"]), ("неверно", tally["неверно"]),
                                        ("не прочитано", tally["не прочитано"])))
              + f"; в среднем {spent / total:.2f} с на кадр")
    if len(ways) == 2:                                # одни и те же кадры: кто что изменил
        first, second = (done[w] for w in ways)
        better = [i for i, (x, y) in enumerate(zip(first, second)) if x != "верно" and y == "верно"]
        worse = [i for i, (x, y) in enumerate(zip(first, second)) if x == "верно" and y != "верно"]
        print(f"  на одних и тех же кадрах: {ways[1]} прочитал верно там, где {ways[0]} не смог — {len(better)}; "
              f"потерял — {len(worse)}")
        for i in better + worse:
            print(f"    {'+' if i in better else '-'} {rows[i][0]['name']} ({rows[i][2].name}): "
                  f"{first[i]} -> {second[i]}")


if __name__ == "__main__":
    main()
