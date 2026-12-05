"""
Плохие фото в эталонах: обратная сторона упаковки и вскрытый (початый, пустой) товар.

    python -m scripts.find_bad_photos scan --out D:\\uznat_tovar\\bad-photos-2026-12-05
    python -m scripts.find_bad_photos apply --csv docs/catalog_cleanup/bad_photos_2026-12-05.csv            # показать
    python -m scripts.find_bad_photos apply --csv docs/catalog_cleanup/bad_photos_2026-12-05.csv --apply
    python -m scripts.find_bad_photos check --dir D:\\uznat_tovar\\catalog-sets\\topup --out D:\\uznat_tovar\\topup-check

Зачем. Фото каталога взяты из открытой базы (Open Food Facts). Среди них есть снимки состава и таблицы калорий
(покупатель так товар не снимает) и снимки вскрытых товаров: початая пачка, пустая бутылка, печенье на тарелке.
Замер 2026-12-04 (docs/benchmark/front_side_hint_2026-12-04.md): на кадрах не с лицевой стороны программа узнаёт товар
в 44–59 % против 85,9 % на лицевых.

scan — каждое активное эталонное фото показывается большой модели «зрение + текст» (Qwen3-VL-4B, та же, что в программе;
движок поднимается сам из models/vision и гасится в конце). Модель отвечает тремя словами: сторона кадра
(лицевая / обратная / другая), вскрыт ли товар, есть ли товар в кадре вообще. Малая модель SigLIP 2 для этого НЕ годится:
проверка 2026-12-05 показала, что на описания «вскрытый товар» она отзывается на целые шоколадки с картинкой шоколада
(20 ошибок из 24). Ничего не меняет: пишет CSV (столбец decision пустой) и страницу с миниатюрами — решает человек.
Столбец left — сколько фото останется у товара, если убрать все его помеченные (0 — по виду товар перестанет узнаваться).

apply — строки с decision=delete удаляются НАСОВСЕМ: запись о фото, его вектор в кэше и сам файл. Решение владельца
05.12.2026. Строки с decision=deactivate выводятся из эталонов, но остаются (файл и запись на месте, вернуть можно
кнопкой). Железное правило: последнее фото товара не удаляется и не выводится — без фото товар не узнать по виду совсем.
check — та же проверка, но для ФАЙЛОВ, которых в базе ещё нет: папка набора в формате scripts/import_catalog.py
(<папка>/<артикул>/<фото>.jpg), обычно только что скачанная scripts/fetch_open_catalog.py --topup. Нужна, чтобы в эталоны
не положить ещё один состав: годным считается только кадр «лицевая сторона, товар целый, товар в кадре».
С --drop негодные файлы из папки удаляются, и дальше scripts/import_catalog.py добавит в каталог только годные.
Базу check не трогает вообще.

После удаления нужно пересобрать индекс:  python -m scripts.rebuild_index --apply --no-backfill --allow-missing
Именно так: без --no-backfill пересборка вернёт удалённые фото в базу из прежнего индекса (у них там остался
вектор), а --allow-missing — согласие на то, что этих векторов в новом индексе не будет.
"""
from __future__ import annotations

import argparse
import base64
import csv
import html
import io
import json
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

from scripts import vision_engine
from scripts.find_non_product_photos import load_image, thumb_data_uri

ROOT = Path(__file__).resolve().parent.parent
COLUMNS = ("image_id", "sku", "product_name", "status", "file", "side", "opened", "no_product", "left",
           "decision", "why")
MAX_SIDE = 1024
SIDE_RU = {"front": "лицевая сторона", "back": "обратная сторона", "other": "сбоку/непонятно"}

PROMPT = (
    "You see one catalogue photo of a grocery product. Answer with JSON only, no other text:\n"
    '{"side": "front" | "back" | "other", "opened": true | false, "no_product": true | false}\n'
    "side=front: the main face of the package, the side with the brand name and the picture, "
    "the side a shopper sees on the shelf.\n"
    "side=back: ingredients list, nutrition table, small print, a barcode close-up.\n"
    "side=other: a side or top view, a close-up of part of the package, too blurry or too dark to tell.\n"
    "opened=true: the package is opened, torn, half eaten, the bottle is empty or half empty, "
    "the product is poured out on a plate, the wrapper is empty rubbish.\n"
    "opened=false: the package is whole and sealed.\n"
    "no_product=true: there is no packaged product in the photo at all (a hand, a room, a screenshot, a logo)."
)


# --------------------------------------------------------------------------- модель


def free_port() -> int:
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


class Engine:
    """Свой движок модели «зрение + текст»: поднимается на свободном порту 127.0.0.1 и гасится в конце."""

    def __init__(self, url: str = "", wait_seconds: float = 300.0):
        self.proc: subprocess.Popen | None = None
        if url:
            self.url = url.rstrip("/")
            return
        if not vision_engine.is_installed(ROOT):
            raise SystemExit("Модели «зрение + текст» нет: python -m scripts.vision_engine")
        from app.core.hardware import nvidia_gpu  # noqa: PLC0415
        gpu_name, _vram = nvidia_gpu()
        exe, device = vision_engine.pick_engine(ROOT, gpu_name)
        port = free_port()
        argv = vision_engine.server_argv(ROOT, port, device, exe)
        print(f"Движок: {exe.name} ({device}), порт {port} — ждём загрузки модели…", flush=True)
        self.proc = subprocess.Popen(argv, cwd=ROOT, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)  # noqa: S603
        self.url = f"http://127.0.0.1:{port}/v1"
        deadline = time.monotonic() + wait_seconds
        while time.monotonic() < deadline:
            if self.proc.poll() is not None:
                raise SystemExit("Движок «зрение + текст» не запустился")
            try:
                with urllib.request.urlopen(self.url + "/models", timeout=3):  # noqa: S310 — только 127.0.0.1
                    return
            except (urllib.error.URLError, OSError, TimeoutError):
                time.sleep(2)
        self.close()
        raise SystemExit("Движок «зрение + текст» не ответил вовремя")

    def close(self) -> None:
        if self.proc is not None and self.proc.poll() is None:
            self.proc.terminate()
            try:
                self.proc.wait(timeout=20)
            except subprocess.TimeoutExpired:
                self.proc.kill()
        self.proc = None

    def ask(self, jpeg: bytes, timeout: float = 180.0) -> dict | None:
        payload = {
            "model": vision_engine.MODEL_NAME,
            "temperature": 0,
            "max_tokens": 80,
            "messages": [{"role": "user", "content": [
                {"type": "text", "text": PROMPT},
                {"type": "image_url",
                 "image_url": {"url": "data:image/jpeg;base64," + base64.b64encode(jpeg).decode("ascii")}},
            ]}],
        }
        req = urllib.request.Request(self.url + "/chat/completions", data=json.dumps(payload).encode("utf-8"),
                                     headers={"Content-Type": "application/json"})
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 — только 127.0.0.1
            body = json.loads(resp.read().decode("utf-8"))
        text = body["choices"][0]["message"]["content"]
        start, end = text.find("{"), text.rfind("}")
        if start < 0 or end < 0:
            return None
        try:
            return json.loads(text[start:end + 1])
        except json.JSONDecodeError:
            return None


def shrink(image) -> bytes:
    im = image.copy()
    if max(im.size) > MAX_SIDE:
        im.thumbnail((MAX_SIDE, MAX_SIDE))
    buf = io.BytesIO()
    im.save(buf, "JPEG", quality=85)
    return buf.getvalue()


def is_bad(row: dict) -> bool:
    """Помечаем: обратная сторона, вскрытый товар или кадр без товара. «Сбоку/непонятно» не трогаем."""
    return row["side"] == "back" or row["opened"] == "да" or row["no_product"] == "да"


def photos_left(rows: list[dict]) -> None:
    """left: сколько фото товара останется, если убрать все его помеченные."""
    good: dict[str, int] = {}
    for r in rows:
        if not is_bad(r):
            good[r["sku"]] = good.get(r["sku"], 0) + 1
    for r in rows:
        r["left"] = good.get(r["sku"], 0)


def why_of(row: dict) -> str:
    parts = []
    if row["no_product"] == "да":
        parts.append("нет товара в кадре")
    if row["opened"] == "да":
        parts.append("вскрытый товар")
    if row["side"] == "back":
        parts.append("обратная сторона")
    return ", ".join(parts) or SIDE_RU.get(row["side"], row["side"])


def write_sheet(path: Path, rows: list[dict], thumbs: dict[str, str]) -> None:
    cards = []
    for n, r in enumerate(rows, 1):
        why = why_of(r)
        if not r["left"]:
            why += ", <b>других фото нет</b>"
        cards.append(
            f'<figure><img src="{thumbs[r["image_id"]]}" alt=""><figcaption><b>№{n}</b> '
            f'{html.escape(r["product_name"])}<br><small>{html.escape(r["sku"])}'
            f'{" · в архиве" if r["status"] == "archived" else ""} · {why}</small></figcaption></figure>')
    path.write_text(
        "<!doctype html><meta charset=utf-8><title>Плохие фото</title><style>body{font:14px sans-serif;margin:16px;"
        "background:#fff;color:#111}main{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}"
        "figure{margin:0;border:1px solid #ccc;padding:6px;border-radius:6px}img{width:100%;height:220px;"
        "object-fit:contain;background:#f4f4f4}</style><h1>Помеченных фото: " + str(len(rows)) + "</h1><main>"
        + "".join(cards) + "</main>", encoding="utf-8")


# --------------------------------------------------------------------------- поиск


def scan(out: Path, csv_path: Path, vision_url: str, limit: int) -> int:
    from app.core.config import get_settings  # noqa: PLC0415
    from app.db.models import Product, ProductImage  # noqa: PLC0415
    from app.db.session import SessionLocal  # noqa: PLC0415
    media = Path(get_settings().media_root)
    db = SessionLocal()
    try:
        products = {p.id: p for p in db.query(Product).all()}
        images = (db.query(ProductImage)
                  .filter(ProductImage.is_active.is_(True), ProductImage.role == "reference")
                  .order_by(ProductImage.product_id, ProductImage.created_at, ProductImage.id).all())
    finally:
        db.close()
    if limit:
        images = images[:limit]
    print(f"Фото в эталонах: {len(images)}")
    engine = Engine(vision_url)
    rows, thumbs, missing, failed = [], {}, 0, 0
    started = time.monotonic()
    try:
        for n, img in enumerate(images, 1):
            path = media / (img.storage_path or "")
            if not img.storage_path or not path.is_file():
                missing += 1
                continue
            image = load_image(path)
            try:
                answer = engine.ask(shrink(image))
            except (OSError, urllib.error.URLError, KeyError, ValueError):
                answer = None
            if answer is None:
                failed += 1
                answer = {}
            p = products.get(img.product_id)
            row = {"image_id": img.id, "sku": p.sku if p else "", "product_name": p.name if p else "",
                   "status": p.status if p else "", "file": img.storage_path,
                   "side": str(answer.get("side", "")).strip().lower() or "other",
                   "opened": "да" if answer.get("opened") is True else "нет",
                   "no_product": "да" if answer.get("no_product") is True else "нет",
                   "left": 0, "decision": "", "why": ""}
            rows.append(row)
            if is_bad(row):
                thumbs[img.id] = thumb_data_uri(image)
            if n % 50 == 0:
                each = (time.monotonic() - started) / n
                print(f"  {n}/{len(images)} — {each:.2f} с на фото, осталось ~{(len(images) - n) * each / 60:.0f} мин",
                      flush=True)
    finally:
        engine.close()
    photos_left(rows)
    for r in rows:
        r["why"] = why_of(r)
    rows.sort(key=lambda r: (not is_bad(r), r["sku"]))
    marked = [r for r in rows if is_bad(r)]
    out.mkdir(parents=True, exist_ok=True)
    write_sheet(out / "photos.html", marked, thumbs)
    csv_path.parent.mkdir(parents=True, exist_ok=True)
    for target, data in ((csv_path, marked), (out / "all_photos.csv", rows)):
        with target.open("w", encoding="utf-8", newline="") as f:
            w = csv.DictWriter(f, fieldnames=COLUMNS, lineterminator="\n")
            w.writeheader()
            w.writerows(data)
    backs = sum(1 for r in rows if r["side"] == "back")
    opened = sum(1 for r in rows if r["opened"] == "да")
    none = sum(1 for r in rows if r["no_product"] == "да")
    print(f"\nПомечено: {len(marked)} из {len(rows)} (обратная сторона {backs}, вскрытый товар {opened}, "
          f"нет товара {none}; нет файла {missing}, модель не ответила {failed}).")
    print(f"Страница: {out / 'photos.html'}\nСписок: {csv_path} (решение — столбец decision: delete или deactivate)")
    return 0


CHECK_COLUMNS = ("sku", "file", "side", "opened", "no_product", "keep", "why")
IMAGE_EXTS = {".jpg", ".jpeg", ".png", ".webp", ".bmp"}


def is_good_front(row: dict) -> bool:
    """Годное новое фото для эталонов: лицевая сторона, товар целый, товар в кадре. «Сбоку/непонятно» не берём —
    замер 2026-12-04 (docs/benchmark/front_side_hint_2026-12-04.md): на нелицевых кадрах узнавание 44–59 % против 85,9 %."""
    return row["side"] == "front" and row["opened"] == "нет" and row["no_product"] == "нет"


def check(folder: Path, out: Path, csv_path: Path, vision_url: str, limit: int, drop: bool) -> int:
    """Проверить ФАЙЛЫ набора (<папка>/<артикул>/<фото>), которых в базе ещё нет. Базу не трогает.
    С drop негодные файлы удаляются из набора (опустевшие папки — тоже)."""
    files = sorted(f for f in folder.glob("*/*") if f.is_file() and f.suffix.lower() in IMAGE_EXTS)
    if limit:
        files = files[:limit]
    if not files:
        print(f"В папке {folder} нет фото", file=sys.stderr)
        return 2
    print(f"Новых фото на проверку: {len(files)}")
    engine = Engine(vision_url)
    rows, thumbs, failed = [], {}, 0
    started = time.monotonic()
    try:
        for n, path in enumerate(files, 1):
            image = load_image(path)
            try:
                answer = engine.ask(shrink(image))
            except (OSError, urllib.error.URLError, KeyError, ValueError):
                answer = None
            if answer is None:
                failed += 1
                answer = {}
            row = {"sku": path.parent.name, "file": f"{path.parent.name}/{path.name}",
                   "side": str(answer.get("side", "")).strip().lower() or "other",
                   "opened": "да" if answer.get("opened") is True else "нет",
                   "no_product": "да" if answer.get("no_product") is True else "нет",
                   "keep": "", "why": ""}
            row["keep"] = "да" if is_good_front(row) else "нет"
            row["why"] = SIDE_RU.get(row["side"], row["side"]) if row["keep"] == "да" else why_of(row)
            rows.append(row)
            thumbs[row["file"]] = thumb_data_uri(image)
            if n % 25 == 0:
                each = (time.monotonic() - started) / n
                print(f"  {n}/{len(files)} — {each:.2f} с на фото, осталось ~{(len(files) - n) * each / 60:.0f} мин",
                      flush=True)
    finally:
        engine.close()
    good = [r for r in rows if r["keep"] == "да"]
    out.mkdir(parents=True, exist_ok=True)
    write_check_sheet(out / "new_photos.html", rows, thumbs)
    csv_path.parent.mkdir(parents=True, exist_ok=True)
    with csv_path.open("w", encoding="utf-8", newline="") as f:
        w = csv.DictWriter(f, fieldnames=CHECK_COLUMNS, lineterminator="\n")
        w.writeheader()
        w.writerows(rows)
    dropped = 0
    if drop:
        for r in rows:
            if r["keep"] == "нет":
                (folder / r["file"]).unlink(missing_ok=True)
                dropped += 1
        for d in sorted(folder.glob("*")):
            if d.is_dir() and not any(d.iterdir()):
                d.rmdir()
    print(f"\nГодных лицевых фото: {len(good)} из {len(rows)} "
          f"(модель не ответила {failed}){f', удалено негодных файлов {dropped}' if drop else ''}.")
    print(f"Страница: {out / 'new_photos.html'}\nСписок: {csv_path}")
    if not drop:
        print("Негодные файлы остались в папке: повторите с --drop, иначе они попадут в каталог.")
    return 0


def write_check_sheet(path: Path, rows: list[dict], thumbs: dict[str, str]) -> None:
    cards = []
    for r in sorted(rows, key=lambda r: (r["keep"] != "да", r["sku"])):
        mark = "годное лицевое" if r["keep"] == "да" else f'НЕ берём: {r["why"]}'
        colour = "#2e7d32" if r["keep"] == "да" else "#b00020"
        cards.append(
            f'<figure><img src="{thumbs[r["file"]]}" alt=""><figcaption><b>{html.escape(r["sku"])}</b><br>'
            f'<small>{html.escape(r["file"].split("/")[-1])}</small><br>'
            f'<small style="color:{colour}">{html.escape(mark)}</small></figcaption></figure>')
    keep = sum(1 for r in rows if r["keep"] == "да")
    path.write_text(
        "<!doctype html><meta charset=utf-8><title>Новые фото</title><style>body{font:14px sans-serif;margin:16px;"
        "background:#fff;color:#111}main{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}"
        "figure{margin:0;border:1px solid #ccc;padding:6px;border-radius:6px}img{width:100%;height:220px;"
        "object-fit:contain;background:#f4f4f4}</style><h1>Новых фото: " + str(len(rows))
        + ", годных лицевых: " + str(keep) + "</h1><main>" + "".join(cards) + "</main>", encoding="utf-8")


# --------------------------------------------------------------------------- применение


def plan(rows: list[dict], images: dict[str, tuple[str, bool]], counts: dict[str, int]) -> list[tuple[dict, str]]:
    """images: image_id -> (product_id, активно ли); counts: product_id -> сколько активных эталонных фото сейчас.
    Итог строки: delete | deactivate | same | skip:<причина>. counts уменьшается по ходу — последнее фото не трогаем."""
    out: list[tuple[dict, str]] = []
    for r in rows:
        decision = (r.get("decision") or "").strip().lower()
        if decision not in {"delete", "deactivate"}:
            continue
        info = images.get(r["image_id"])
        if info is None:
            out.append((r, "skip:нет такого фото"))
            continue
        product_id, active = info
        if not active and decision == "deactivate":
            out.append((r, "same"))
            continue
        if counts.get(product_id, 0) <= 1:
            out.append((r, "skip:последнее фото товара"))
            continue
        counts[product_id] = counts.get(product_id, 0) - 1
        out.append((r, decision))
    return out


def apply(csv_path: Path, do_apply: bool) -> int:
    from app.core.config import get_settings  # noqa: PLC0415
    from app.db.models import ImageEmbedding, ProductImage  # noqa: PLC0415
    from app.db.session import SessionLocal  # noqa: PLC0415
    from app.services import audit  # noqa: PLC0415
    from app.services.product_images import PhotoRegistry  # noqa: PLC0415
    with csv_path.open(encoding="utf-8", newline="") as f:
        rows = list(csv.DictReader(f))
    media = Path(get_settings().media_root)
    db = SessionLocal()
    try:
        images = {i: (pid, bool(a))
                  for i, pid, a in db.query(ProductImage.id, ProductImage.product_id, ProductImage.is_active)}
        counts: dict[str, int] = {}
        for _i, pid, active in db.query(ProductImage.id, ProductImage.product_id, ProductImage.is_active):
            if active:
                counts[pid] = counts.get(pid, 0) + 1
        steps = plan(rows, images, dict(counts))
        words = {"delete": "УДАЛИТЬ насовсем", "deactivate": "вывести из эталонов", "same": "уже выведено"}
        for r, outcome in steps:
            print(f"{r['sku']} «{r['product_name']}» {r['file']}: "
                  f"{words.get(outcome, 'ПРОПУСК — ' + outcome[5:])}")
        to_delete = [r for r, o in steps if o == "delete"]
        to_off = [r for r, o in steps if o == "deactivate"]
        skipped = [(r, o) for r, o in steps if o.startswith("skip")]
        print(f"\nК удалению насовсем: {len(to_delete)}; к выводу из эталонов: {len(to_off)}; "
              f"уже выведено: {sum(o == 'same' for _r, o in steps)}; пропуск: {len(skipped)}")
        if not do_apply:
            print("Ничего не изменено (запустите с --apply).")
            return 0
        reg, actor = PhotoRegistry(db), audit.AuditActor(None, "console")
        for r in to_off:
            product_id = images[r["image_id"]][0]
            _row, before, after = reg.change(r["image_id"], active=False, product_id=product_id)
            if "active" in after:
                audit.record(db, "catalog.photo.deactivated", actor=actor, target_type="product",
                             target_id=product_id,
                             before={"image_id": r["image_id"], "active": before["active"]},
                             after={"image_id": r["image_id"], "active": after["active"]},
                             reason=(r.get("why") or "").strip() or "плохое фото (проверка фото)")
        gone_files = 0
        for r in to_delete:
            image_id = r["image_id"]
            product_id = images[image_id][0]
            row = db.get(ProductImage, image_id)
            path = media / (row.storage_path or "") if row is not None and row.storage_path else None
            audit.record(db, "catalog.photo.deleted", actor=actor, target_type="product", target_id=product_id,
                         before={"image_id": image_id, "file": r["file"], "sha256": row.sha256 if row else ""},
                         after={}, reason=(r.get("why") or "").strip() or "плохое фото (проверка фото)")
            db.query(ImageEmbedding).filter(ImageEmbedding.image_id == image_id).delete(synchronize_session=False)
            if row is not None:
                db.delete(row)
            if path is not None and path.is_file():
                path.unlink()
                gone_files += 1
        db.commit()
        print(f"Готово: удалено насовсем — {len(to_delete)} (файлов стёрто {gone_files}); "
              f"выведено из эталонов — {len(to_off)}.")
        if to_delete:
            print("Теперь пересоберите индекс:\n"
                  "  python -m scripts.rebuild_index --apply --no-backfill --allow-missing\n"
                  "  (без --no-backfill удалённые фото вернутся в базу из прежнего индекса)")
        return 0
    finally:
        db.close()


def main(argv=None) -> int:
    for stream in (sys.stdout, sys.stderr):      # в названиях товаров бывают знаки, которых нет в кодировке окна
        try:
            stream.reconfigure(errors="replace")
        except (AttributeError, ValueError):
            pass
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    s = sub.add_parser("scan", help="найти плохие фото (ничего не меняет)")
    s.add_argument("--out", required=True, help="папка для страницы с миниатюрами (на D)")
    s.add_argument("--csv", default="docs/catalog_cleanup/bad_photos.csv", help="список помеченных")
    s.add_argument("--vision-url", default="", help="адрес уже запущенного движка (иначе поднимается свой)")
    s.add_argument("--limit", type=int, default=0, help="проверить только первые N фото (для пробы)")
    a = sub.add_parser("apply", help="применить решения из столбца decision")
    a.add_argument("--csv", required=True)
    a.add_argument("--apply", action="store_true", help="записать в базу (иначе только показать)")
    c = sub.add_parser("check", help="проверить НОВЫЕ файлы набора, которых в базе ещё нет (базу не трогает)")
    c.add_argument("--dir", required=True, help="папка набора: <папка>/<артикул>/<фото>.jpg")
    c.add_argument("--out", required=True, help="папка для страницы с миниатюрами (на D)")
    c.add_argument("--csv", default="", help="список ответов модели (по умолчанию <out>/new_photos.csv)")
    c.add_argument("--vision-url", default="", help="адрес уже запущенного движка (иначе поднимается свой)")
    c.add_argument("--limit", type=int, default=0, help="проверить только первые N фото (для пробы)")
    c.add_argument("--drop", action="store_true", help="удалить негодные файлы из папки набора")
    args = ap.parse_args(argv)
    if args.cmd == "scan":
        return scan(Path(args.out), Path(args.csv), args.vision_url, args.limit)
    if args.cmd == "check":
        folder = Path(args.dir)
        if not folder.is_dir():
            print(f"Нет папки: {folder}", file=sys.stderr)
            return 2
        out = Path(args.out)
        return check(folder, out, Path(args.csv) if args.csv else out / "new_photos.csv",
                     args.vision_url, args.limit, args.drop)
    path = Path(args.csv)
    if not path.is_file():
        print(f"Нет файла: {path}", file=sys.stderr)
        return 2
    return apply(path, args.apply)


if __name__ == "__main__":
    raise SystemExit(main())
