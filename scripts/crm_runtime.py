"""
Встроенная среда для CRM (ShopBase, папка crm/) на Windows без Docker: PHP 8.3+ и MariaDB 10.11.

Используется:
  - при установке (scripts/install.py): скачивает PHP (с проверкой SHA-256), cacert.pem и MariaDB в runtime/php и
    runtime/mariadb, записывает CRM_INTEGRATION_TOKEN, CRM_URL и UZNAT_PUBLIC_URL в .env;
  - при запуске (scripts/start_demo.py): при первом запуске инициализирует базу MariaDB, запускает её, прогоняет
    crm/scripts/setup.php (создание qarz_db и все миграции) и запускает встроенный веб-сервер PHP на порту 8080
    (или свободном) как службу единой программы. При выходе аккуратно останавливает MariaDB.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request
import zipfile
from dataclasses import dataclass
from pathlib import Path

PHP_RELEASES_URL = "https://windows.php.net/downloads/releases/releases.json"
PHP_DOWNLOAD_BASE = "https://windows.php.net/downloads/releases/"
CACERT_URL = "https://curl.se/ca/cacert.pem"
MARIADB_URL_TMPL = "https://archive.mariadb.org/mariadb-10.11.{patch}/winx64-packages/mariadb-10.11.{patch}-winx64.zip"
REQUIRED_PHP_EXTS = ("curl", "fileinfo", "gd", "mbstring", "openssl", "pdo_mysql")
DEFAULT_CRM_PORT = 8080
DEFAULT_DB_PORT = 3307
DB_NAME = "qarz_db"


def has_crm(root: Path) -> bool:
    return (root / "crm" / "public" / "index.php").is_file()


def php_exe(root: Path) -> Path:
    return root / "runtime" / "php" / ("php.exe" if sys.platform.startswith("win") else "php")


def mariadb_bin_dir(root: Path) -> Path:
    return root / "runtime" / "mariadb" / "bin"


def find_mariadb_bin(root: Path, *names: str) -> Path | None:
    bdir = mariadb_bin_dir(root)
    for name in names:
        p = bdir / name
        if p.is_file():
            return p
    return None


def is_installed(root: Path) -> bool:
    return (
        has_crm(root)
        and php_exe(root).is_file()
        and find_mariadb_bin(root, "mariadbd.exe", "mysqld.exe") is not None
        and find_mariadb_bin(root, "mariadb-install-db.exe", "mysql_install_db.exe") is not None
    )


def crm_data_dir(root: Path) -> Path:
    """Папка данных CRM: data/crm внутри проекта, если путь ASCII без пробелов (требование MariaDB на Windows),
    иначе %ProgramData%\\UznatTovar\\crm."""
    candidate = root / "data" / "crm"
    s = str(candidate)
    if s.isascii() and " " not in s:
        return candidate
    base = Path(os.environ.get("ProgramData") or "C:/ProgramData")
    return base / "UznatTovar" / "crm"


def _download_file(url: str, dest: Path, out=print) -> None:
    dest.parent.mkdir(parents=True, exist_ok=True)
    if dest.is_file():
        return
    tmp = dest.with_suffix(dest.suffix + ".part")
    out(f"  скачиваю {url}...")
    req = urllib.request.Request(url, headers={"User-Agent": "UznatTovar-Installer/1.0"})
    with urllib.request.urlopen(req, timeout=120) as resp, open(tmp, "wb") as fh:
        shutil.copyfileobj(resp, fh, length=1024 * 256)
    tmp.replace(dest)


def _url_exists(url: str) -> bool:
    req = urllib.request.Request(url, method="HEAD", headers={"User-Agent": "UznatTovar-Installer/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            return 200 <= resp.status < 400
    except Exception:  # noqa: BLE001
        return False


def _sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest().lower()


def _fetch_php(root: Path, dl_dir: Path, out=print) -> bool:
    if php_exe(root).is_file():
        out("  PHP уже установлен")
        return True
    try:
        req = urllib.request.Request(PHP_RELEASES_URL, headers={"User-Agent": "UznatTovar-Installer/1.0"})
        with urllib.request.urlopen(req, timeout=30) as resp:
            releases = json.loads(resp.read().decode("utf-8"))
        php_zip = None
        for branch in ("8.3", "8.4"):
            b = releases.get(branch)
            if not isinstance(b, dict):
                continue
            keys = sorted((k for k in b if re.match(r"^nts-vs\d+-x64$", k)), reverse=True)
            if not keys:
                continue
            pkg = b[keys[0]]
            rel_path = (pkg.get("zip") or {}).get("path")
            sha = ((pkg.get("zip") or {}).get("sha256") or "").lower()
            if not rel_path:
                continue
            dest = dl_dir / rel_path
            _download_file(PHP_DOWNLOAD_BASE + rel_path, dest, out=out)
            if sha and _sha256_file(dest) != sha:
                dest.unlink(missing_ok=True)
                raise RuntimeError("не совпала контрольная сумма PHP")
            php_zip = dest
            break
        if php_zip is None:
            raise RuntimeError("подходящая сборка PHP 8.3/8.4 NTS x64 не найдена")

        php_dir = root / "runtime" / "php"
        tmp_dir = root / "runtime" / "_php_tmp"
        shutil.rmtree(tmp_dir, ignore_errors=True)
        with zipfile.ZipFile(php_zip, "r") as zf:
            zf.extractall(tmp_dir)
        if not (tmp_dir / "php.exe").is_file():
            raise RuntimeError("в архиве PHP нет php.exe")
        for ext in REQUIRED_PHP_EXTS:
            if not (tmp_dir / "ext" / f"php_{ext}.dll").is_file():
                raise RuntimeError(f"в архиве PHP нет расширения {ext}")
        shutil.rmtree(php_dir, ignore_errors=True)
        php_dir.parent.mkdir(parents=True, exist_ok=True)
        tmp_dir.replace(php_dir)

        try:
            _download_file(CACERT_URL, php_dir / "cacert.pem", out=out)
        except Exception as exc:  # noqa: BLE001
            out(f"  cacert.pem не скачался ({exc}) — продолжу без него")
        return True
    except Exception as exc:  # noqa: BLE001
        out(f"  не удалось установить PHP: {exc}")
        return False


def _fetch_mariadb(root: Path, dl_dir: Path, out=print) -> bool:
    if find_mariadb_bin(root, "mariadbd.exe", "mysqld.exe") is not None:
        out("  MariaDB уже установлена")
        return True
    try:
        db_zip = None
        for patch in range(30, 5, -1):
            url = MARIADB_URL_TMPL.format(patch=patch)
            dest = dl_dir / f"mariadb-10.11.{patch}-winx64.zip"
            if dest.is_file() or _url_exists(url):
                _download_file(url, dest, out=out)
                db_zip = dest
                break
        if db_zip is None:
            raise RuntimeError("архив MariaDB 10.11 для Windows x64 не найден")

        tmp_dir = root / "runtime" / "_mariadb_tmp"
        shutil.rmtree(tmp_dir, ignore_errors=True)
        with zipfile.ZipFile(db_zip, "r") as zf:
            zf.extractall(tmp_dir)
        db_root = tmp_dir
        if not (db_root / "bin").is_dir():
            subs = [p for p in tmp_dir.iterdir() if p.is_dir()]
            if subs:
                db_root = subs[0]
        if not (db_root / "bin").is_dir():
            raise RuntimeError("в архиве MariaDB нет папки bin")
        for junk in ("mysql-test", "sql-bench", "data", "debug", "docs"):
            shutil.rmtree(db_root / junk, ignore_errors=True)
        db_dir = root / "runtime" / "mariadb"
        shutil.rmtree(db_dir, ignore_errors=True)
        db_dir.parent.mkdir(parents=True, exist_ok=True)
        db_root.replace(db_dir)
        shutil.rmtree(tmp_dir, ignore_errors=True)
        return True
    except Exception as exc:  # noqa: BLE001
        out(f"  не удалось установить MariaDB: {exc}")
        return False


def fetch(root: Path, out=print) -> bool:
    """Скачать и распаковать встроенные PHP и MariaDB для CRM (в runtime/php и runtime/mariadb)."""
    if not has_crm(root):
        return True
    if not sys.platform.startswith("win"):
        out("  встроенная установка PHP/MariaDB поддерживается только в Windows (в Linux используйте Docker)")
        return False
    dl_dir = root / "data" / "install-crm"
    try:
        ok_php = _fetch_php(root, dl_dir, out=out)
        ok_db = _fetch_mariadb(root, dl_dir, out=out)
        if ok_php and ok_db:
            shutil.rmtree(dl_dir, ignore_errors=True)
        return ok_php and ok_db
    except Exception as exc:  # noqa: BLE001
        out(f"  ошибка подготовки CRM: {exc}")
        return False


# ------------------------------------------------------------------ конфигурация и запуск


def _port_busy(port: int) -> bool:
    try:
        with socket.create_connection(("127.0.0.1", port), timeout=0.3):
            return True
    except OSError:
        return False


def pick_free_port(preferred: int, exclude: set[int] | None = None) -> int:
    skip = exclude or set()
    p = preferred
    while p in skip or _port_busy(p):
        p += 1
    return p


def _write_php_ini(root: Path, data_dir: Path) -> Path:
    php_dir = root / "runtime" / "php"
    ini_path = php_dir / "php.ini"
    ext_dir = (php_dir / "ext").as_posix()
    err_log = (data_dir / "logs" / "php-error.log").as_posix()
    sess_dir = (data_dir / "sessions").as_posix()
    lines = [
        "; Создаётся автоматически при запуске «Узнать товар» + CRM.",
        f'extension_dir = "{ext_dir}"',
        *[f"extension={ext}" for ext in REQUIRED_PHP_EXTS],
        "date.timezone = Asia/Tashkent",
        "default_charset = UTF-8",
        "memory_limit = 256M",
        "upload_max_filesize = 12M",
        "post_max_size = 16M",
        "max_execution_time = 60",
        "display_errors = Off",
        "log_errors = On",
        f'error_log = "{err_log}"',
        f'session.save_path = "{sess_dir}"',
    ]
    ca = php_dir / "cacert.pem"
    if ca.is_file():
        ca_s = ca.as_posix()
        lines += [f'curl.cainfo = "{ca_s}"', f'openssl.cafile = "{ca_s}"']
    ini_path.write_text("\r\n".join(lines) + "\r\n", encoding="utf-8")
    return ini_path


def _write_my_ini(root: Path, data_dir: Path, db_port: int) -> Path:
    ini_path = data_dir / "my.ini"
    base = (root / "runtime" / "mariadb").as_posix()
    mysql_data = (data_dir / "mysql").as_posix()
    err_log = (data_dir / "logs" / "mariadb-error.log").as_posix()
    lines = [
        "[mysqld]",
        f"basedir={base}",
        f"datadir={mysql_data}",
        f"port={db_port}",
        "bind-address=127.0.0.1",
        "character-set-server=utf8mb4",
        "collation-server=utf8mb4_general_ci",
        "innodb_buffer_pool_size=128M",
        "max_connections=40",
        f"log_error={err_log}",
        "",
        "[client]",
        "default-character-set=utf8mb4",
    ]
    ini_path.write_text("\r\n".join(lines) + "\r\n", encoding="utf-8")
    return ini_path


def _new_db_secret() -> str:
    alphabet = "abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789"
    return "".join(secrets.choice(alphabet) for _ in range(24))


def _ensure_db_initialized(root: Path, data_dir: Path, db_port: int, out=print) -> str:
    marker = data_dir / "mysql.initialized"
    secret_file = data_dir / "db.secret"
    mysql_data = data_dir / "mysql"
    if marker.is_file() and secret_file.is_file() and mysql_data.is_dir():
        return secret_file.read_text(encoding="utf-8").strip()

    shutil.rmtree(mysql_data, ignore_errors=True)
    mysql_data.mkdir(parents=True, exist_ok=True)
    install_db = find_mariadb_bin(root, "mariadb-install-db.exe", "mysql_install_db.exe")
    if install_db is None:
        raise RuntimeError("не найден mariadb-install-db.exe в runtime/mariadb/bin")
    secret = _new_db_secret()
    out("  первый запуск CRM: создаю базу данных MariaDB...")
    res = subprocess.run(
        [str(install_db), f"--datadir={mysql_data}", f"--password={secret}", f"--port={db_port}"],
        cwd=str(root), capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=120,
    )
    if res.returncode != 0:
        raise RuntimeError(f"mariadb-install-db завершился с кодом {res.returncode}: {(res.stderr or res.stdout or '')[:400]}")
    secret_file.write_text(secret, encoding="utf-8")
    marker.write_text(time.strftime("%Y-%m-%d %H:%M:%S"), encoding="utf-8")
    return secret


def _php_str(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def _write_crm_config(data_dir: Path, db_port: int, db_secret: str, uznat_port: int, token: str) -> Path:
    cfg = data_dir / "config.php"
    content = (
        "<?php\n"
        "return [\n"
        "    'db' => [\n"
        "        'host'     => '127.0.0.1',\n"
        f"        'port'     => {db_port},\n"
        f"        'database' => '{DB_NAME}',\n"
        "        'user'     => 'root',\n"
        f"        'password' => {_php_str(db_secret)},\n"
        "        'charset'  => 'utf8mb4',\n"
        "    ],\n"
        "    'company' => [\n"
        "        'name' => 'ShopBase',\n"
        "    ],\n"
        "    'force_https_cookies' => false,\n"
        "    'device_approval' => true,\n"
        "    'login_max_attempts' => 5,\n"
        "    'login_lockout_minutes' => 15,\n"
        "    'session_idle_minutes' => 30,\n"
        "    'overdue_critical_days' => 14,\n"
        "    'uznat' => [\n"
        f"        'url'        => 'http://127.0.0.1:{uznat_port}',\n"
        f"        'token'      => {_php_str(token)},\n"
        f"        'public_url' => 'http://localhost:{uznat_port}',\n"
        "    ],\n"
        "];\n"
    )
    cfg.write_text(content, encoding="utf-8")
    return cfg


def _wait_tcp(host: str, port: int, timeout: float = 30.0) -> bool:
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            with socket.create_connection((host, port), timeout=1.0):
                return True
        except OSError:
            time.sleep(0.3)
    return False


@dataclass
class CrmRuntime:
    crm_port: int
    db_port: int
    db_proc: subprocess.Popen
    db_secret: str
    root: Path
    data_dir: Path
    php_argv: list[str]
    env: dict[str, str]

    def stop(self) -> None:
        if self.db_proc.poll() is not None:
            return
        admin = find_mariadb_bin(self.root, "mariadb-admin.exe", "mysqladmin.exe")
        if admin is not None:
            try:
                env = {**os.environ, "MYSQL_PWD": self.db_secret}
                subprocess.run(
                    [str(admin), "--protocol=tcp", "-h", "127.0.0.1", "-P", str(self.db_port), "-u", "root", "shutdown"],
                    env=env, capture_output=True, timeout=15,
                )
            except Exception:  # noqa: BLE001
                pass
        try:
            self.db_proc.wait(timeout=10)
        except subprocess.TimeoutExpired:
            self.db_proc.terminate()
            try:
                self.db_proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                self.db_proc.kill()


def start_crm(root: Path, *, uznat_port: int, crm_token: str, preferred_port: int = DEFAULT_CRM_PORT,
              tie_child=None, out=print) -> CrmRuntime:
    """Подготовить данные CRM, запустить MariaDB, прогнать setup.php и вернуть параметры запуска PHP-сервера."""
    data_dir = crm_data_dir(root)
    for sub in ("logs", "run", "sessions", "backups", "mysql",
                "storage/logs", "storage/run", "storage/backups", "storage/uploads/clients",
                "uploads/products", "uploads/brand", "brand", "net"):
        (data_dir / sub).mkdir(parents=True, exist_ok=True)

    db_port = pick_free_port(DEFAULT_DB_PORT)
    crm_port = pick_free_port(preferred_port, exclude={uznat_port, db_port})

    ini_php = _write_php_ini(root, data_dir)
    secret = _ensure_db_initialized(root, data_dir, db_port, out=out)
    ini_my = _write_my_ini(root, data_dir, db_port)
    cfg_path = _write_crm_config(data_dir, db_port, secret, uznat_port, crm_token)

    mysqld = find_mariadb_bin(root, "mariadbd.exe", "mysqld.exe")
    mysql_client = find_mariadb_bin(root, "mariadb.exe", "mysql.exe")
    if mysqld is None or mysql_client is None:
        raise RuntimeError("не найдены исполняемые файлы MariaDB в runtime/mariadb/bin")

    log_dir = root / "logs"
    log_dir.mkdir(parents=True, exist_ok=True)
    db_log = open(log_dir / "crm-db.log", "wb")
    db_proc = subprocess.Popen(
        [str(mysqld), f"--defaults-file={ini_my}"],
        cwd=str(root), stdout=db_log, stderr=subprocess.STDOUT,
    )
    if tie_child is not None:
        try:
            tie_child(db_proc)
        except Exception:  # noqa: BLE001
            pass

    if not _wait_tcp("127.0.0.1", db_port, timeout=30.0) or db_proc.poll() is not None:
        db_log.close()
        raise RuntimeError(f"MariaDB не запустилась на порту {db_port} (смотрите logs/crm-db.log)")

    crm_env = {
        **os.environ,
        "QARZ_CONFIG": str(cfg_path),
        "QARZ_PROJECT_DIR": str(root / "crm"),
        "QARZ_MYSQL_BIN": str(mysql_client),
        "QARZ_DB_HOST": "127.0.0.1",
        "QARZ_DB_PORT": str(db_port),
        "QARZ_DB_NAME": DB_NAME,
        "QARZ_DB_USER": "root",
        "QARZ_DB_PASSWORD": secret,
        "QARZ_STORAGE_DIR": str(data_dir / "storage"),
        "QARZ_UPLOADS_DIR": str(data_dir / "uploads"),
        "QARZ_BRAND_DIR": str(data_dir / "brand"),
        "QARZ_NET_DIR": str(data_dir / "net"),
        "QARZ_LAUNCHER_LOG_DIR": str(data_dir / "logs"),
        "UZNAT_URL": f"http://127.0.0.1:{uznat_port}",
        "UZNAT_TOKEN": crm_token,
        "UZNAT_PUBLIC_URL": f"http://localhost:{uznat_port}",
    }

    setup_res = subprocess.run(
        [str(php_exe(root)), "-c", str(ini_php), str(root / "crm" / "scripts" / "setup.php")],
        cwd=str(root / "crm"), env=crm_env, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=90,
    )
    if setup_res.returncode != 0:
        out("  ошибка настройки базы CRM:")
        out(((setup_res.stdout or "") + (setup_res.stderr or ""))[-1500:])
        raise RuntimeError("crm/scripts/setup.php завершился с ошибкой")

    php_argv = [
        str(php_exe(root)), "-c", str(ini_php),
        "-S", f"0.0.0.0:{crm_port}",
        "-t", str(root / "crm" / "public"),
        str(root / "crm" / "scripts" / "router.php"),
    ]
    return CrmRuntime(
        crm_port=crm_port, db_port=db_port, db_proc=db_proc, db_secret=secret,
        root=root, data_dir=data_dir, php_argv=php_argv, env=crm_env,
    )
