#!/usr/bin/env bash
# Тест мастера первого запуска на ЧИСТОЙ базе (без демо-данных):
#   docker compose down -v && QARZ_SEED_DEMO=0 docker compose up -d && bash tests/setup_wizard.sh
# Пароль владельца генерируется случайно и нигде не печатается.
# Без down -v (этап 7.10): второй экземпляр на отдельной пустой базе, демо-база не трогается —
#   docker compose exec -T db mariadb -uroot -proot -e "CREATE DATABASE qarz_wiz"
#   (в Git Bash обязательно MSYS_NO_PATHCONV=1, иначе /app/... в -e превратится в C:/Program Files/Git/app/...)
#   MSYS_NO_PATHCONV=1 docker compose run -d --rm --name qarz-wiz -p 127.0.0.1:8091:8000 -e QARZ_DB_NAME=qarz_wiz -e QARZ_DB_USER=root \
#     -e QARZ_DB_PASSWORD=root -e QARZ_SEED_DEMO=0 -e QARZ_STORAGE_DIR=/app/storage/wiz/storage \
#     -e QARZ_UPLOADS_DIR=/app/storage/wiz/uploads -e QARZ_BRAND_DIR=/app/storage/wiz/brand app
#   WIZ_DB=qarz_wiz WIZ_DIR=storage/wiz bash tests/setup_wizard.sh http://localhost:8091
#   docker stop qarz-wiz; docker compose exec -T db mariadb -uroot -proot -e "DROP DATABASE qarz_wiz"; rm -rf storage/wiz
set -u
BASE="${1:-http://localhost:8080}"
WIZ_DB="${WIZ_DB:-qarz_pro}"
WIZ_DIR="${WIZ_DIR:-}"
JAR="$(mktemp)"; JAR2="$(mktemp)"
trap 'rm -f "$JAR" "$JAR2"' EXIT
FAIL=0
ok()  { echo "  [OK]  $*"; }
bad() { echo "  [FAIL] $*"; FAIL=1; }
csrf() { curl -s -b "$1" -c "$1" "$BASE$2" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
PASS="$(head -c 18 /dev/urandom | base64 | tr -dc 'a-zA-Z0-9' | head -c 16)"

loc=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JAR" "$BASE/login")
[[ "$loc" == */setup ]] && ok "пустая база: /login ведёт на /setup" || bad "/login → $loc"

T="$(csrf "$JAR" /setup)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" \
  --data-urlencode "shop_name=Wizard Shop" --data-urlencode "full_name=Test Owner" --data-urlencode "username=owner.test" \
  --data-urlencode "shop_phone=+998 90 111 22 33" --data-urlencode "password=$PASS" --data-urlencode "password_confirm=${PASS}x" "$BASE/setup")
body="$(curl -s -b "$JAR" -c "$JAR" "$BASE/setup")"
[[ "$loc" == */setup ]] && grep -q 'role="alert"' <<<"$body" && grep -q 'owner.test' <<<"$body" \
  && grep -q 'value="+998 90 111 22 33"' <<<"$body" && grep -q 'data-bp' <<<"$body" \
  && ok "разные пароли: ошибка, введённый логин и телефон сохранены; шаг «Ваш магазин» с предпросмотром" || bad "разные пароли: $loc"

T="$(csrf "$JAR" /setup)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" \
  --data-urlencode "shop_name=Wizard Shop" --data-urlencode "full_name=Test" --data-urlencode "username=owner.test" \
  --data-urlencode "password=short" --data-urlencode "password_confirm=short" "$BASE/setup")
[[ "$loc" == */setup ]] && ok "короткий пароль отклонён" || bad "короткий пароль: $loc"

# Логотип (этап 7.10): SVG — отказ; PNG — принят. Файлы для curl -F — в папке проекта (curl Windows не видит /tmp).
LOGO_TMP="$(mktemp -d ./.wiz_logo.XXXXXX)"
trap 'rm -f "$JAR" "$JAR2"; rm -rf "$LOGO_TMP"' EXIT
docker compose exec -T app php -r '$i=imagecreatetruecolor(256,256);imagefilledrectangle($i,0,0,256,256,imagecolorallocate($i,30,110,70));imagepng($i);' > "$LOGO_TMP/logo.png"
printf '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="50" height="50"/></svg>' > "$LOGO_TMP/logo.svg"
# Знак валюты (₸) передаём файлом: не-ASCII в аргументах командной строки родной curl для Windows
# превращает в «?». Файл — рядом с логотипом, в папке проекта: /tmp из MSYS этот curl тоже не видит.
printf '\342\202\270' > "$LOGO_TMP/currency.txt"; CUR="$(cat "$LOGO_TMP/currency.txt")"
T="$(csrf "$JAR" /setup)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --form-string "_csrf=$T" --form-string "shop_name=Wizard Shop" \
  --form-string "full_name=Test Owner" --form-string "username=owner.test" --form-string "password=$PASS" --form-string "password_confirm=$PASS" \
  -F "shop_logo=@$LOGO_TMP/logo.svg;type=image/svg+xml" "$BASE/setup")
body="$(curl -s -b "$JAR" -c "$JAR" "$BASE/setup")"
[[ "$loc" == */setup ]] && grep -q 'SVG' <<<"$body" && ok "мастер: SVG-логотип отклонён, владелец не создан" || bad "мастер: SVG → $loc"

T="$(csrf "$JAR" /setup)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --form-string "_csrf=$T" --form-string "shop_name=Wizard Shop" \
  --form-string "full_name=Test Owner" --form-string "username=owner.test" --form-string "password=$PASS" --form-string "password_confirm=$PASS" \
  --form-string "shop_phone=+998 90 111 22 33" --form-string "shop_address=Fergana, Mustaqillik 12" \
  -F "currency_label=<$LOGO_TMP/currency.txt" \
  -F "shop_logo=@$LOGO_TMP/logo.png;type=image/png" "$BASE/setup")
[[ "$loc" == */dashboard ]] && ok "владелец создан, сразу вход" || bad "создание: $loc"
wsql() { docker compose exec -T db mariadb -uroot -proot "$WIZ_DB" -N -e "$1" 2>/dev/null | tr -d '\r'; }
[ "$(wsql "SELECT setting_value FROM app_settings WHERE setting_key='shop_phone'")|$(wsql "SELECT setting_value FROM app_settings WHERE setting_key='shop_address'")" = "+998 90 111 22 33|Fergana, Mustaqillik 12" ] \
  && ok "мастер: телефон и адрес для чека сохранены" || bad "мастер: телефон/адрес не сохранены"
# Этап 7.18: валюта спрашивается в мастере — и сразу видна на ценах, без похода в настройки.
[ "$(wsql "SELECT setting_value FROM app_settings WHERE setting_key='currency_label'")" = "$CUR" ] \
  && ok "мастер: валюта сохранена" || bad "мастер: валюта не сохранена"
curl -s -b "$JAR" "$BASE/products" | grep -q -- "$CUR" && ok "валюта из мастера — на экране" || bad "валюты из мастера нет на экране"
LOGO="$(wsql "SELECT setting_value FROM app_settings WHERE setting_key='shop_logo'")"
case "$LOGO" in /uploads/brand/logo_*.png) ok "мастер: логотип сохранён ($LOGO)";; *) bad "мастер: логотип '$LOGO'";; esac
curl -s -b "$JAR" "$BASE/dashboard" | grep -q "src=\"$LOGO\"" && ok "логотип из мастера — в шапке" || bad "в шапке нет логотипа из мастера"
if [ -n "$WIZ_DIR" ]; then
  r="$(docker compose exec -T app php -r 'require "app/autoload.php"; $d = $argv[1]; $f = App\Services\BrandIcon::parse((string) @file_get_contents("$d/shop.ico")); $j = json_decode((string) @file_get_contents("$d/brand.json"), true); echo ($f === null ? 0 : count($f)) . "|" . ($j["name"] ?? "") . "|" . ($j["shortcut"] ?? "");' "$WIZ_DIR/brand" | tr -d '\r')"
  [ "$r" = "6|Wizard Shop|Wizard Shop" ] && ok "мастер: brand/shop.ico (6 кадров) и brand.json с названием — для ярлыков Windows" || bad "мастер: brand-файлы '$r'"
fi
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/settings")
[ "$code" = "200" ] && ok "владелец открывает настройки (роль owner)" || bad "/settings → $code"

loc=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JAR2" "$BASE/setup")
[[ "$loc" == */login ]] && ok "после создания /setup закрыт" || bad "повторный /setup → $loc"
T="$(csrf "$JAR2" /login)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR2" -c "$JAR2" --data-urlencode "_csrf=$T" \
  --data-urlencode "shop_name=Evil" --data-urlencode "full_name=Intruder" --data-urlencode "username=hacker" \
  --data-urlencode "password=$PASS" --data-urlencode "password_confirm=$PASS" "$BASE/setup")
[[ "$loc" == */login ]] && ok "POST /setup при существующем владельце ничего не создаёт" || bad "повторный POST /setup → $loc"
T="$(csrf "$JAR2" /login)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR2" -c "$JAR2" --data-urlencode "_csrf=$T" \
  --data-urlencode "username=owner.test" --data-urlencode "password=$PASS" "$BASE/login")
[[ "$loc" == */dashboard ]] && ok "обычный вход новым паролем" || bad "вход: $loc"
n=$(docker compose exec -T db mariadb -uroot -proot "$WIZ_DB" -N -e "SELECT COUNT(*) FROM users" 2>/dev/null | tr -d '\r')
[ "$n" = "1" ] && ok "в базе ровно один сотрудник" || bad "сотрудников в базе: $n"

echo; [ $FAIL -eq 0 ] && echo "ИТОГ: всё прошло" || echo "ИТОГ: есть проблемы"; exit $FAIL
