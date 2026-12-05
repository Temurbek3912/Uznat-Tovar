"""
Разбор снимков из магазина по товарам: подписать неподписанные кадры, чтобы на них можно было замерить точность.

    python -m scripts.label_shop_photos embed --photos D:\\snimki-magazina-2026-11-23\\foto --out D:\\snimki-magazina-2026-11-23\\razbor
    python -m scripts.label_shop_photos name  --out D:\\snimki-magazina-2026-11-23\\razbor
    python -m scripts.label_shop_photos group --out D:\\snimki-magazina-2026-11-23\\razbor
    python -m scripts.label_shop_photos match --out D:\\snimki-magazina-2026-11-23\\razbor
    python -m scripts.label_shop_photos sheet --out D:\\snimki-magazina-2026-11-23\\razbor

Зачем. Владелец снял товары в магазине телефоном, но кадры не подписаны — неизвестно, какой товар на каждом.
Без подписи замерить точность нельзя. Программа готовит ЧЕРНОВИК, а решает человек: он смотрит листы с
миниатюрами и дописывает в labels.csv, какой это товар.

* embed — каждый кадр один раз считается ТОЙ ЖЕ моделью поиска по виду, что в работающей программе
  (models.embedder из config.yaml). Отпечатки ложатся в vectors.npz. Это самый долгий шаг; дальше он не
  повторяется, и замер берёт те же отпечатки — значит, замер видит ровно то, что видит живая программа.
* name — большая модель «зрение + текст» (Qwen3-VL-4B, та же, что в программе) читает название с упаковки
  с КАЖДОГО кадра. Движок поднимается сам и гасится в конце. Надёжность средняя: на снимках из магазина одна
  и та же надпись читается по-разному («Черноголовка» стала и «Чернооловка», и «Берноголовка»), поэтому
  название — подсказка человеку, а не истина.
* group — кадры склеиваются в группы по виду (полная связь, только подряд идущие кадры). Нужно для сверки
  глазами и как столбец в photos.csv; на разбивку по товарам не влияет.
* match — главный черновой шаг. Кадры делятся на ПОДХОДЫ СЪЁМКИ (draft_runs): владелец снимал товар несколькими
  кадрами подряд, потом брал следующий, и смена товара видна по провалу похожести кадров. Каждому подходу
  подбирается товар каталога по прочитанному названию (база ТОЛЬКО НА ЧТЕНИЕ). Разрезать подход лучше лишний
  раз, чем слить два товара: лишний разрез человек сведёт одним именем, а слитые товары испортят замер.
* sheet — листы с миниатюрами: строка = один подход. ЭТО И СМОТРИТ ЧЕЛОВЕК.

Что заполняет человек в labels.csv: product_id (товар каталога) или foreign=да и label (своё имя товара).
Один товар, снятый в разные минуты, получает одно и то же имя — тогда замер считает его одним товаром.
Кадр, на котором товара не видно (крышка, дно, только штрихкод, только полка), оставляют без разметки —
в замер он не пойдёт.

Ничего не меняет: пишет только в папку --out и читает базу в режиме mode=ro.
Замер по готовой разметке: python -m ml.benchmark_shop_photos --razbor <папка>
"""
from __future__ import annotations

import argparse
import base64
import csv
import difflib
import html
import io
import json
import re
import sqlite3
import sys
import time
import unicodedata
from pathlib import Path

import numpy as np

ROOT = Path(__file__).resolve().parent.parent
PHOTO_SUFFIXES = (".jpg", ".jpeg", ".png", ".webp")
VECTORS = "vectors.npz"
GROUPS = "groups.csv"
NAMES = "names.csv"
NAME_COLUMNS = ("file", "model_name", "model_brand", "model_volume", "readable")
LABELS = "labels.csv"
PHOTOS = "photos.csv"
PHOTO_COLUMNS = ("file", "group", "run", "product_key", "model_name", "model_brand", "model_volume",
                 "readable")
DEFAULT_THRESHOLD = 0.88
RUN_SPLIT = 0.70                 # ниже — кадр уже не похож на предыдущий: начался другой товар
RUN_SURE = 0.90                  # выше — тот же кадр того же товара, разные надписи ничего не меняют
DEFAULT_BRAND_RATIO = 0.78       # насколько похожи должны быть два написания марки
VISION_MAX_SIDE = 1024
LABEL_COLUMNS = ("product_key", "photos", "frames", "example_file", "model_name", "model_brand", "model_volume",
                 "suggest_sku", "suggest_product_id", "suggest_name", "suggest_score",
                 "product_id", "foreign", "label", "note")

PROMPT = (
    "You see photos of ONE grocery product, taken in a shop with a phone. Answer with JSON only, no other text:\n"
    '{"name": "...", "brand": "...", "volume": "...", "readable": true | false}\n'
    "name: the product name exactly as printed on the package, in the script it is printed in "
    "(do not translate, do not invent). Keep it short: brand plus what it is.\n"
    "brand: the brand name alone.\n"
    'volume: the size printed on the package, like "1.5 l", "500 ml", "200 g". Empty if not visible.\n'
    "readable=false: the package text cannot be read, or there is no single product in the photos."
)


# --------------------------------------------------------------------------- отпечатки


def photo_files(folder: Path) -> list[Path]:
    """Снимки в твёрдом порядке по имени. У телефона в имени время съёмки, поэтому имя = порядок съёмки."""
    return sorted(p for p in folder.iterdir() if p.suffix.lower() in PHOTO_SUFFIXES)


def load_rgb(path: Path) -> np.ndarray:
    from scripts.find_non_product_photos import load_image  # noqa: PLC0415
    return np.asarray(load_image(path))


def embed(photos: Path, out: Path, batch: int) -> int:
    from app.core.config import get_settings  # noqa: PLC0415
    from app.pipeline.embedder import create_embedder, model_signature, model_version  # noqa: PLC0415
    from app.pipeline.ml_runtime import embedder_device  # noqa: PLC0415
    import os  # noqa: PLC0415

    files = photo_files(photos)
    if not files:
        print(f"В папке нет снимков: {photos}", file=sys.stderr)
        return 2
    settings = get_settings()
    device, _threads = embedder_device(os.environ)
    embedder = create_embedder(settings.embedder, device=device)
    signature = model_signature(embedder)
    version = model_version(signature) or ""
    print(f"Снимков: {len(files)}. Модель: {settings.embedder.name} ({version}), считает: "
          f"{'видеокарта' if device == 'cuda' else 'процессор'}", flush=True)
    vectors: list[np.ndarray] = []
    started = time.monotonic()
    for start in range(0, len(files), batch):
        chunk = files[start:start + batch]
        vectors.append(np.atleast_2d(embedder.embed([load_rgb(p) for p in chunk])))
        done = min(start + batch, len(files))
        each = (time.monotonic() - started) / done
        print(f"  {done}/{len(files)} — {each:.2f} с на кадр, осталось ~{(len(files) - done) * each / 60:.0f} мин",
              flush=True)
    matrix = np.concatenate(vectors).astype(np.float32)
    out.mkdir(parents=True, exist_ok=True)
    np.savez(out / VECTORS, files=np.array([p.name for p in files]), vectors=matrix,
             folder=np.array([str(photos)]), model_version=np.array([version]),
             model=np.array([json.dumps(signature, ensure_ascii=False, sort_keys=True)]))
    print(f"\nОтпечатки: {out / VECTORS} ({matrix.shape[0]} x {matrix.shape[1]})")
    return 0


def read_vectors(out: Path) -> tuple[list[str], np.ndarray, Path, str]:
    path = out / VECTORS
    if not path.is_file():
        raise SystemExit(f"Сначала шаг embed: нет файла {path}")
    data = np.load(path, allow_pickle=False)
    return ([str(f) for f in data["files"]], data["vectors"].astype(np.float32),
            Path(str(data["folder"][0])), str(data["model_version"][0]))


# --------------------------------------------------------------------------- группы


def cluster(vectors: np.ndarray, threshold: float) -> list[int]:
    """Номер группы для каждого кадра. Только подряд идущие кадры; кадр входит в группу, если похож на ВСЕ её кадры
    (полная связь) — так группа не уползает с товара на товар за несколько шагов."""
    if len(vectors) == 0:
        return []
    groups = [0]
    members = [vectors[0]]
    for i in range(1, len(vectors)):
        sims = np.stack(members) @ vectors[i]
        if float(sims.min()) >= threshold:
            groups.append(groups[-1])
            members.append(vectors[i])
        else:
            groups.append(groups[-1] + 1)
            members = [vectors[i]]
    return groups


def group_sizes(groups: list[int]) -> dict[int, int]:
    sizes: dict[int, int] = {}
    for g in groups:
        sizes[g] = sizes.get(g, 0) + 1
    return sizes


def write_groups_sheet(path: Path, folder: Path, files: list[str], groups: list[int], per_group: int) -> None:
    """Страницы с миниатюрами: по группам, чтобы человек глазами увидел, где склеилось лишнее."""
    from scripts.find_non_product_photos import load_image, thumb_data_uri  # noqa: PLC0415
    blocks = []
    sizes = group_sizes(groups)
    for g in sorted(sizes):
        picked = [f for f, gg in zip(files, groups) if gg == g]
        shown = picked if len(picked) <= per_group else [picked[round(i * (len(picked) - 1) / (per_group - 1))]
                                                        for i in range(per_group)]
        cards = []
        for name in shown:
            uri = thumb_data_uri(load_image(folder / name))
            cards.append(f'<figure><img src="{uri}" alt=""><figcaption><small>{html.escape(name)}</small>'
                         f'</figcaption></figure>')
        blocks.append(f'<section><h2>Группа {g} — кадров {sizes[g]}'
                      f'{"" if len(picked) <= per_group else f" (показано {len(shown)})"}</h2>'
                      f'<main>{"".join(cards)}</main></section>')
    path.write_text(
        "<!doctype html><meta charset=utf-8><title>Снимки магазина по группам</title><style>body{font:14px sans-serif;"
        "margin:16px;background:#fff;color:#111}main{display:grid;grid-template-columns:repeat(auto-fill,"
        "minmax(180px,1fr));gap:10px}figure{margin:0;border:1px solid #ccc;padding:4px;border-radius:6px}"
        "img{width:100%;height:200px;object-fit:contain;background:#f4f4f4}h2{margin:18px 0 6px}</style>"
        f"<h1>Групп: {len(sizes)}, кадров: {len(files)}</h1>" + "".join(blocks), encoding="utf-8")


def group(out: Path, threshold: float, per_group: int) -> int:
    files, vectors, folder, version = read_vectors(out)
    groups = cluster(vectors, threshold)
    sizes = group_sizes(groups)
    with (out / GROUPS).open("w", encoding="utf-8", newline="") as fh:
        w = csv.writer(fh, lineterminator="\n")
        w.writerow(["file", "group"])
        w.writerows(zip(files, groups))
    write_groups_sheet(out / "groups.html", folder, files, groups, per_group)
    big = sorted(sizes.items(), key=lambda kv: -kv[1])[:5]
    print(f"Кадров: {len(files)}; групп: {len(sizes)} (порог {threshold}); модель {version}")
    print(f"Самые большие группы: " + ", ".join(f"№{g} — {n}" for g, n in big))
    print(f"Одиночных кадров: {sum(1 for n in sizes.values() if n == 1)}")
    print(f"Список: {out / GROUPS}\nСтраница для сверки глазами: {out / 'groups.html'}")
    return 0


def read_groups(out: Path) -> list[tuple[str, int]]:
    path = out / GROUPS
    if not path.is_file():
        raise SystemExit(f"Сначала шаг group: нет файла {path}")
    with path.open(encoding="utf-8", newline="") as fh:
        return [(r["file"], int(r["group"])) for r in csv.DictReader(fh)]


# --------------------------------------------------------------------------- названия


def shrink(image) -> bytes:
    im = image.copy()
    if max(im.size) > VISION_MAX_SIDE:
        im.thumbnail((VISION_MAX_SIDE, VISION_MAX_SIDE))
    buf = io.BytesIO()
    im.save(buf, "JPEG", quality=85)
    return buf.getvalue()


def ask_photos(engine, jpegs: list[bytes], timeout: float = 180.0) -> dict | None:
    """Кадр (или несколько кадров одного товара) -> что модель прочитала на упаковке."""
    content: list[dict] = [{"type": "text", "text": PROMPT}]
    for jpeg in jpegs:
        content.append({"type": "image_url",
                        "image_url": {"url": "data:image/jpeg;base64," + base64.b64encode(jpeg).decode("ascii")}})
    return engine.ask_content(content, timeout=timeout)


def name(out: Path, vision_url: str, limit: int, resume: bool) -> int:
    """Название читается с КАЖДОГО кадра отдельно. Так надёжнее, чем по группам: один товар снят и спереди, и сзади,
    и такие кадры по виду не похожи — любая разбивка по виду их разведёт. Группы нужны потом только для сверки."""
    from scripts.find_bad_photos import Engine  # noqa: PLC0415
    from scripts.find_non_product_photos import load_image  # noqa: PLC0415

    files, _vectors, folder, _version = read_vectors(out)
    if limit:
        files = files[:limit]
    done: dict[str, dict] = {}
    if resume and (out / NAMES).is_file():
        with (out / NAMES).open(encoding="utf-8", newline="") as fh:
            done = {r["file"]: r for r in csv.DictReader(fh)}
        print(f"Уже прочитано: {len(done)}", flush=True)
    todo = [f for f in files if f not in done]
    print(f"Кадров прочитать: {len(todo)} из {len(files)}", flush=True)
    engine = _engine_with_content(Engine(vision_url)) if todo else None
    started = time.monotonic()
    try:
        for n, file in enumerate(todo, 1):
            try:
                answer = ask_photos(engine, [shrink(load_image(folder / file))])
            except Exception:  # noqa: BLE001 — движок мог не ответить: кадр просто останется без названия
                answer = None
            answer = answer or {}
            done[file] = {"file": file,
                          "model_name": str(answer.get("name", "")).strip(),
                          "model_brand": str(answer.get("brand", "")).strip(),
                          "model_volume": str(answer.get("volume", "")).strip(),
                          "readable": "да" if answer.get("readable") is not False else "нет"}
            each = (time.monotonic() - started) / n
            if n % 10 == 0 or n == len(todo):
                print(f"  {n}/{len(todo)} — {each:.2f} с на кадр, осталось ~{(len(todo) - n) * each / 60:.0f} мин",
                      flush=True)
                write_names(out, files, done)
    finally:
        if engine is not None:
            engine.close()
    write_names(out, files, done)
    unread = sum(1 for f in files if done.get(f, {}).get("readable") == "нет" or not done.get(f, {}).get("model_name"))
    print(f"\nНазвания по кадрам: {out / NAMES}. Не прочитано: {unread} из {len(files)}.")
    return 0


def write_names(out: Path, files: list[str], done: dict[str, dict]) -> None:
    with (out / NAMES).open("w", encoding="utf-8", newline="") as fh:
        w = csv.DictWriter(fh, fieldnames=NAME_COLUMNS, lineterminator="\n")
        w.writeheader()
        w.writerows(done[f] for f in files if f in done)


def _engine_with_content(engine):
    """Движку из find_bad_photos добавляется ask_content: там один кадр, здесь несколько."""
    import json as _json  # noqa: PLC0415
    import urllib.request  # noqa: PLC0415
    from scripts import vision_engine  # noqa: PLC0415

    def ask_content(content: list[dict], timeout: float = 180.0) -> dict | None:
        payload = {"model": vision_engine.MODEL_NAME, "temperature": 0, "max_tokens": 200,
                   "messages": [{"role": "user", "content": content}]}
        req = urllib.request.Request(engine.url + "/chat/completions", data=_json.dumps(payload).encode("utf-8"),
                                     headers={"Content-Type": "application/json"})
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 — только 127.0.0.1
            body = _json.loads(resp.read().decode("utf-8"))
        text = body["choices"][0]["message"]["content"]
        start, end = text.find("{"), text.rfind("}")
        if start < 0 or end < 0:
            return None
        try:
            return _json.loads(text[start:end + 1])
        except _json.JSONDecodeError:
            return None

    engine.ask_content = ask_content
    return engine


# --------------------------------------------------------------------------- сопоставление с каталогом

_CYR_TO_LAT = str.maketrans({
    "а": "a", "б": "b", "в": "v", "г": "g", "д": "d", "е": "e", "ё": "e", "ж": "j", "з": "z", "и": "i", "й": "i",
    "к": "k", "л": "l", "м": "m", "н": "n", "о": "o", "п": "p", "р": "r", "с": "s", "т": "t", "у": "u", "ф": "f",
    "х": "h", "ц": "c", "ч": "c", "ш": "s", "щ": "s", "ъ": "", "ы": "i", "ь": "", "э": "e", "ю": "u", "я": "a",
})
_STOP = {"and", "the", "of", "for", "drink", "no", "new"}


def fold(text: str) -> str:
    """Одна запись слова: строчные, кириллица в латиницу, без знаков. Так «ХАЙДРОЛАЙФ» и «Hydrolife» сходятся."""
    low = unicodedata.normalize("NFKD", str(text)).lower()
    low = "".join(c for c in low if not unicodedata.combining(c))
    return re.sub(r"[^a-z0-9 ]+", " ", low.translate(_CYR_TO_LAT))
    

def tokens(text: str) -> list[str]:
    return [w for w in fold(text).split() if len(w) > 1 and w not in _STOP]


def norm_volume(text: str) -> str:
    """«1.5 L», «1,5 л», «1500 ml», «500 г» -> одна запись: «1.5l» (объём) или «0.5kg» (вес).
    Не разобрали — пустая строка. Запятая в числе приводится к точке ДО чистки знаков, иначе «1,5 л» станет «5 л»."""
    low = unicodedata.normalize("NFKD", str(text)).lower()
    low = "".join(c for c in low if not unicodedata.combining(c)).translate(_CYR_TO_LAT)
    low = re.sub(r"(?<=\d)[,.](?=\d)", ".", low)
    m = re.search(r"(\d+(?:\.\d+)?)\s*(ml|cl|l|mg|g|kg)\b", low)
    if m is None:
        return ""
    number, unit = float(m.group(1)), m.group(2)
    factor = {"ml": 0.001, "cl": 0.01, "l": 1.0, "mg": 0.000001, "g": 0.001, "kg": 1.0}[unit]
    big = "kg" if unit in ("mg", "g", "kg") else "l"
    return f"{number * factor:g}{big}"


def core_tokens(name: str, brand: str) -> list[str]:
    """Слова названия, которых нет в марке и которые не объём: ими Coca-Cola Zero отличается от Coca-Cola."""
    brand_words = set(tokens(brand))
    out = []
    for w in tokens(name):
        if w in brand_words or w.isdigit() or re.fullmatch(r"\d+(ml|l|g|kg)", w):
            continue
        if w not in out:
            out.append(w)
    return sorted(out)


def product_key(brand: str, name: str, volume: str) -> str:
    """Черновое «кто это»: марка | объём | отличающие слова. Человек потом правит в labels.csv."""
    brand_key = " ".join(tokens(brand)) or " ".join(tokens(name)[:1])
    return "|".join((brand_key, norm_volume(volume), " ".join(core_tokens(name, brand))))


def brand_similar(a: str, b: str, ratio: float = DEFAULT_BRAND_RATIO) -> bool:
    """Два написания одной марки. Большая модель читает надпись с ошибками: «ЧЕРНОГОЛОВКА» на разных кадрах стала
    «Черноголов», «Чернооловка», «Берноголовка». Поэтому марки сравниваются не на равенство, а на похожесть букв."""
    fa, fb = " ".join(fold(a).split()), " ".join(fold(b).split())
    if not fa or not fb:
        return False
    if fa == fb:
        return True
    if len(fa) >= 4 and len(fb) >= 4 and (fa in fb or fb in fa):
        return True
    return difflib.SequenceMatcher(None, fa, fb).ratio() >= ratio


def draft_runs(sims: list[float], brands: list[str], volumes: list[str], split: float = RUN_SPLIT,
               sure: float = RUN_SURE) -> list[int]:
    """Номер «подхода съёмки» для каждого кадра: владелец снимал товар несколькими кадрами подряд, потом брал
    следующий. sims[i] — похожесть кадра i на предыдущий (sims[0] не используется).

    Главное — вид кадра: соседние кадры одного товара похожи, смена товара видна по провалу похожести. Прочитанное
    название только ДОБАВЛЯЕТ разрезы, и только когда разошлись И марка, И объём: две соседние бутылки воды разных
    марок по виду похожи. Одной марки мало — большая модель читает надпись с ошибками, и по одной марке подходы
    рассыпались бы в пыль. Кадр без прочитанной надписи (дно бутылки, крышка, штрихкод) подход не разрывает."""
    if not brands:
        return []
    runs = [0]
    seen = [brands[0]]
    volume = volumes[0]
    for i in range(1, len(brands)):
        brand = brands[i].strip()
        known = [b for b in seen[-3:] if b.strip()]
        other_brand = bool(brand) and bool(known) and not any(brand_similar(brand, b) for b in known)
        other_volume = bool(volume) and bool(volumes[i]) and norm_volume(volume) != norm_volume(volumes[i])
        if sims[i] < split or (sims[i] < sure and other_brand and other_volume):
            runs.append(runs[-1] + 1)
            seen = [brand]
            volume = volumes[i]
        else:
            runs.append(runs[-1])
            seen.append(brand)
            volume = volume or volumes[i]
    return runs


def most_common(values: list[str]) -> str:
    """Самое частое непустое написание; при равенстве — самое длинное (в нём обычно больше прочитано)."""
    counts: dict[str, int] = {}
    for v in values:
        if str(v).strip():
            counts[v] = counts.get(v, 0) + 1
    if not counts:
        return ""
    return max(counts, key=lambda v: (counts[v], len(v)))


def canonical_brands(brands: list[str]) -> dict[str, str]:
    """Все написания марки -> одно, самое частое. Жадно: самые частые написания становятся главными."""
    counts: dict[str, int] = {}
    for b in brands:
        if str(b).strip():
            counts[b] = counts.get(b, 0) + 1
    heads: list[str] = []
    out: dict[str, str] = {}
    for brand in sorted(counts, key=lambda b: (-counts[b], -len(b), b)):
        head = next((h for h in heads if brand_similar(brand, h)), "")
        if not head:
            heads.append(brand)
            head = brand
        out[brand] = head
    return out


def match_score(asked: str, catalog_name: str) -> float:
    """Доля слов прочитанного названия, которые есть в названии товара каталога (0..1)."""
    want, have = set(tokens(asked)), set(tokens(catalog_name))
    if not want:
        return 0.0
    return len(want & have) / len(want)


def best_match(asked: str, catalog: list[tuple[str, str, str]]) -> tuple[str, str, str, float]:
    """catalog: (product_id, sku, name) -> лучший товар и счёт. При равном счёте — более короткое название."""
    best = ("", "", "", 0.0)
    for product_id, sku, cat_name in catalog:
        score = match_score(asked, cat_name)
        if score > best[3] or (score == best[3] and score > 0 and len(cat_name) < len(best[2])):
            best = (product_id, sku, cat_name, score)
    return best


def load_catalog(db_path: Path) -> list[tuple[str, str, str]]:
    db = sqlite3.connect(f"file:{db_path.as_posix()}?mode=ro", uri=True)
    try:
        rows = db.execute("select id, sku, name from products where status != 'archived' order by sku").fetchall()
    finally:
        db.close()
    return [(str(a), str(b or ""), str(c or "")) for a, b, c in rows]


def read_names(out: Path) -> list[dict]:
    path = out / NAMES
    if not path.is_file():
        raise SystemExit(f"Сначала шаг name: нет файла {path}")
    with path.open(encoding="utf-8", newline="") as fh:
        return list(csv.DictReader(fh))


def ranges(numbers: list[int]) -> str:
    """[1,2,3,7,8] -> «1-3, 7-8»: какими кадрами съёмки занят подход."""
    out, start, prev = [], None, None
    for n in sorted(numbers):
        if start is None:
            start = prev = n
        elif n == prev + 1:
            prev = n
        else:
            out.append((start, prev))
            start = prev = n
    if start is not None:
        out.append((start, prev))
    return ", ".join(f"{a}-{b}" if a != b else str(a) for a, b in out)


def match(out: Path, db: Path, min_score: float) -> int:
    """Единица разметки — ПОДХОД СЪЁМКИ (кадры одного товара подряд). Сводить подходы одного товара и отделять
    соседние товары — дело человека: он ставит один и тот же product_id (или одно и то же имя в label)."""
    rows = read_names(out)
    files, vectors, _folder, _version = read_vectors(out)
    groups = dict(read_groups(out)) if (out / GROUPS).is_file() else {}
    by_file = {r["file"]: r for r in rows}
    rows = [by_file[f] for f in files if f in by_file]
    if len(rows) != len(files):
        print(f"ВНИМАНИЕ: названий прочитано {len(rows)} из {len(files)} кадров — остальные без разметки")
    place = {r["file"]: i + 1 for i, r in enumerate(rows)}
    picked = np.stack([vectors[files.index(r["file"])] for r in rows])
    sims = [1.0] + [float(picked[i - 1] @ picked[i]) for i in range(1, len(rows))]

    brands = [r["model_brand"] or r["model_name"] for r in rows]
    volumes = [r["model_volume"] for r in rows]
    runs = draft_runs(sims, brands, volumes)
    heads = canonical_brands(brands)

    by_run: dict[int, list[dict]] = {}
    for r, run in zip(rows, runs):
        by_run.setdefault(run, []).append(r)
    run_key: dict[int, str] = {}
    run_name: dict[int, dict] = {}
    for run, group_rows in by_run.items():
        brand = heads.get(most_common([r["model_brand"] or r["model_name"] for r in group_rows]), "")
        volume = most_common([r["model_volume"] for r in group_rows])
        longest = max(group_rows, key=lambda r: len(r["model_name"]))
        run_key[run] = f"{run + 1:03d} {product_key(brand, longest['model_name'], volume)}"
        run_name[run] = {"model_name": longest["model_name"], "model_brand": brand or longest["model_brand"],
                         "model_volume": volume}
    for r, run in zip(rows, runs):
        r["product_key"] = run_key[run]
    with (out / PHOTOS).open("w", encoding="utf-8", newline="") as fh:
        w = csv.DictWriter(fh, fieldnames=PHOTO_COLUMNS, lineterminator="\n")
        w.writeheader()
        for r, run in zip(rows, runs):
            w.writerow({"file": r["file"], "group": groups.get(r["file"], ""), "run": run + 1,
                        "product_key": r["product_key"], "model_name": r["model_name"],
                        "model_brand": r["model_brand"], "model_volume": r["model_volume"],
                        "readable": r["readable"]})

    catalog = load_catalog(db)
    out_rows, hit = [], 0
    for run in sorted(by_run):
        group_rows = by_run[run]
        read = run_name[run]
        asked = f"{read['model_brand']} {read['model_name']}".strip()
        product_id, sku, cat_name, score = best_match(asked, catalog)
        good = score >= min_score
        hit += good
        out_rows.append({"product_key": run_key[run], "photos": len(group_rows),
                         "frames": ranges([place[r["file"]] for r in group_rows]),
                         "example_file": group_rows[0]["file"], "model_name": read["model_name"],
                         "model_brand": read["model_brand"], "model_volume": read["model_volume"],
                         "suggest_sku": sku if good else "", "suggest_product_id": product_id if good else "",
                         "suggest_name": cat_name if good else "", "suggest_score": f"{score:.2f}",
                         "product_id": "", "foreign": "", "label": "", "note": ""})
    with (out / LABELS).open("w", encoding="utf-8", newline="") as fh:
        w = csv.DictWriter(fh, fieldnames=LABEL_COLUMNS, lineterminator="\n")
        w.writeheader()
        w.writerows(out_rows)
    print(f"Кадров: {len(rows)}; подходов съёмки: {len(by_run)}; товаров в каталоге: {len(catalog)}; "
          f"товар каталога предложен для {hit} подходов.")
    print(f"Кадр -> подход: {out / PHOTOS}\nПодходы: {out / LABELS}")
    print("Дальше человек: листы с миниатюрами (шаг sheet), в labels.csv заполнить product_id (товар каталога) "
          "или foreign=да и label (своё имя товара). Один товар, снятый дважды, — одно и то же имя в обеих строках.")
    return 0


# --------------------------------------------------------------------------- листы для сверки глазами


def pick_evenly(items: list[str], count: int) -> list[str]:
    """Ровно count кадров, растянутых по всей группе: первый, последний и середина."""
    if len(items) <= count:
        return list(items)
    return [items[round(i * (len(items) - 1) / (count - 1))] for i in range(count)]


def sheet(out: Path, per_row: int, rows_per_sheet: int, cell: int) -> int:
    """Листы с миниатюрами: строка — один черновой товар, по строкам подписан номер. Это и смотрит человек:
    видно сразу, склеились ли в одну строку разные товары."""
    from PIL import Image, ImageDraw  # noqa: PLC0415
    from scripts.find_non_product_photos import load_image  # noqa: PLC0415

    labels_path = out / LABELS
    if not labels_path.is_file():
        raise SystemExit(f"Сначала шаг match: нет файла {labels_path}")
    with labels_path.open(encoding="utf-8", newline="") as fh:
        labels = list(csv.DictReader(fh))
    with (out / PHOTOS).open(encoding="utf-8", newline="") as fh:
        photos = list(csv.DictReader(fh))
    _files, _vectors, folder, _version = read_vectors(out)
    by_key: dict[str, list[str]] = {}
    for r in photos:
        by_key.setdefault(r["product_key"], []).append(r["file"])

    sheets_dir = out / "listy"
    sheets_dir.mkdir(parents=True, exist_ok=True)
    for old in sheets_dir.glob("list_*.jpg"):
        old.unlink()
    pad, left = 4, 46
    made = 0
    for start in range(0, len(labels), rows_per_sheet):
        chunk = labels[start:start + rows_per_sheet]
        canvas = Image.new("RGB", (left + per_row * (cell + pad) + pad,
                                   len(chunk) * (cell + pad) + pad), "white")
        draw = ImageDraw.Draw(canvas)
        for row, label in enumerate(chunk):
            number = start + row + 1
            y = pad + row * (cell + pad)
            draw.text((4, y + cell // 2 - 4), f"{number}", fill="black")
            for col, file in enumerate(pick_evenly(by_key.get(label["product_key"], []), per_row)):
                thumb = load_image(folder / file)
                thumb.thumbnail((cell, cell))
                canvas.paste(thumb, (left + col * (cell + pad) + (cell - thumb.width) // 2 + pad,
                                     y + (cell - thumb.height) // 2))
        made += 1
        canvas.save(sheets_dir / f"list_{made:02d}.jpg", "JPEG", quality=80)
        print(f"лист {made:02d}: строки {start + 1}-{start + len(chunk)} — " +
              "; ".join(f"{start + i + 1}) {r['model_brand']} {r['model_name']} {r['model_volume']} "
                        f"[{r['photos']} кадр.]" for i, r in enumerate(chunk)))
    print(f"\nЛистов: {made} в {sheets_dir}. Номер строки = номер строки labels.csv (считая с 1).")
    return 0


# --------------------------------------------------------------------------- запуск


def main(argv=None) -> int:
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(errors="replace")
        except (AttributeError, ValueError):
            pass
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    e = sub.add_parser("embed", help="посчитать отпечатки кадров моделью поиска по виду (самый долгий шаг)")
    e.add_argument("--photos", required=True, help="папка со снимками магазина")
    e.add_argument("--out", required=True, help="папка для разметки (на D, рядом со снимками)")
    e.add_argument("--batch", type=int, default=8)
    g = sub.add_parser("group", help="склеить подряд идущие кадры в группы «один товар»")
    g.add_argument("--out", required=True)
    g.add_argument("--threshold", type=float, default=DEFAULT_THRESHOLD, help=f"порог похожести (по умолчанию {DEFAULT_THRESHOLD})")
    g.add_argument("--per-group", type=int, default=12, help="сколько кадров группы показать на странице")
    n = sub.add_parser("name", help="прочитать название с упаковки большой моделью «зрение + текст» (каждый кадр)")
    n.add_argument("--out", required=True)
    n.add_argument("--vision-url", default="", help="адрес уже запущенного движка (иначе поднимается свой)")
    n.add_argument("--limit", type=int, default=0, help="только первые N кадров (для пробы)")
    n.add_argument("--fresh", action="store_true", help="читать заново, не продолжать прежний names.csv")
    m = sub.add_parser("match", help="сопоставить названия с каталогом (база только на чтение)")
    m.add_argument("--out", required=True)
    m.add_argument("--db", default="data/lite/shop.db")
    m.add_argument("--min-score", type=float, default=0.6, help="с какой доли совпавших слов предлагать товар")
    t = sub.add_parser("sheet", help="листы с миниатюрами по черновым товарам — для сверки глазами")
    t.add_argument("--out", required=True)
    t.add_argument("--per-row", type=int, default=6, help="кадров в строке")
    t.add_argument("--rows", type=int, default=6, help="строк на листе")
    t.add_argument("--cell", type=int, default=190, help="размер миниатюры")
    args = ap.parse_args(argv)
    if args.cmd == "embed":
        return embed(Path(args.photos), Path(args.out), args.batch)
    if args.cmd == "group":
        return group(Path(args.out), args.threshold, args.per_group)
    if args.cmd == "name":
        return name(Path(args.out), args.vision_url, args.limit, resume=not args.fresh)
    if args.cmd == "match":
        return match(Path(args.out), Path(args.db), args.min_score)
    return sheet(Path(args.out), args.per_row, args.rows, args.cell)


if __name__ == "__main__":
    raise SystemExit(main())
