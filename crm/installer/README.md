# installer — установка ShopBase как обычной программы

Полная инструкция (для владельца магазина и для разработчика): **`docs/INSTALLER.md`**.

Коротко: на компьютере с Windows и интернетом дважды кликните **`make_installer.cmd`** — он сам скачает PHP,
MariaDB и всё остальное и соберёт `output\ShopBase-Setup-<версия>.exe`.

| Файл | Что это |
|---|---|
| `make_installer.cmd` / `make_installer.ps1` | сборка «одной кнопкой» (скачивает всё нужное, Inno Setup — через winget) |
| `build_installer.ps1` | сборка из заранее скачанных файлов (ручной вариант) |
| `shopbase.iss` | скрипт Inno Setup: мастер установки, ярлыки, автозапуск, обновление поверх работающей программы, удаление (данные остаются) |
| `launcher\ShopBase.cs` | `ShopBase.exe` — запуск без окна консоли (собирается при сборке штатным `csc.exe`) |
| `launcher\launch.ps1` | то, что запускает значок: папка данных `C:\ProgramData\ShopBase`, база, сервер, бот, окно, трей, копия при выходе |
| `launcher\app_icon.ico` | значок программы; рисует `tools\make_icon.php` (нужен PHP с GD) |

Папки `stage`, `downloads`, `output` появляются при сборке и в поставку не входят.
