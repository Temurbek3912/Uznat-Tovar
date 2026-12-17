#!/usr/bin/env bash
# Дымовой тест на живой программе (Docker-среда, демо-данные):
#   bash tests/smoke.sh [адрес]      по умолчанию http://localhost:8080
# Входит под демо-владельцем, открывает все страницы, проводит продажу в долг, платёж и возврат
# через настоящие формы (с CSRF-токеном) и проверяет, что в логе PHP нет предупреждений.
set -u
BASE="${1:-http://localhost:8080}"
USER_LOGIN="${QARZ_SMOKE_USER:-nishonova}"
USER_PASS="${QARZ_SMOKE_PASS:-543210}"
JAR="$(mktemp)"
FAIL=0
trap 'rm -f "$JAR"' EXIT

ok()   { echo "  [OK]  $*"; }
bad()  { echo "  [FAIL] $*"; FAIL=1; }
csrf() { curl -s -b "$JAR" -c "$JAR" "$BASE$1" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
qsql0() { docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "$1" 2>/dev/null | tr -d '\r'; }
# Режим скрытности (этап 7.3): после входа суммы скрыты — проверки страниц с суммами сначала нажимают «Показать».
show_amounts() {
  local jar="$1" t
  t="$(curl -s -b "$jar" -c "$jar" "$BASE/dashboard" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
  MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -b "$jar" -c "$jar" --data-urlencode "_csrf=$t" --data-urlencode "redirect=/dashboard" "$BASE/privacy/show"
}

echo "== Вход"
TOKEN="$(csrf /login)"
code=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" -c "$JAR" \
  --data-urlencode "_csrf=$TOKEN" --data-urlencode "username=$USER_LOGIN" --data-urlencode "password=$USER_PASS" "$BASE/login")
case "$code" in *dashboard*) ok "вход: $code";; *) bad "вход: $code";; esac
show_amounts "$JAR"

echo "== Страницы"
for p in /dashboard /reports/income "/dashboard/chart-data?period=month" /clients /clients/1 /clients/create /clients/1/edit \
         /products "/products?new=1" "/products?view=grid&sort=price&stock=low&cat=1" /products/1/edit /products/receive "/products/receive?add=1" "/products/receive/search?q=a" "/products/search?q=a" \
         /products/categories /products/stock "/products/stock?show=all" /barcodes "/barcodes?pick=1,4,5&n=2" "/barcodes?receipt=999999" "/barcodes/print?p%5B1%5D=2&p%5B4%5D=1" /reports/sales /sales/create /sales/1/receipt /sales/1/return /reports/returns \
         /clients/debts "/clients/debts?status=overdue" "/clients/debts?status=paid" /reports "/reports/export.csv" /settings "/clients/search?q=a" /settings/activity \
         "/settings/activity?action=login&page=2" "/settings?tab=backup" /cash "/settings?tab=shop" /debts/mass "/debts/mass?group=week" /broadcast /dev/ui; do
  body="$(curl -s -b "$JAR" -c "$JAR" -w '\n%{http_code}' "$BASE$p")"
  code="${body##*$'\n'}"
  if [ "$code" != "200" ]; then bad "$p → $code"; continue; fi
  if grep -qiE '(Fatal error|Warning:|Notice:|Deprecated:|Uncaught)' <<<"$body"; then bad "$p → PHP-ошибка в ответе"; continue; fi
  # Строгий CSP (script-src 'self'): встроенные <script> и обработчики on*= браузер не выполнит — их быть не должно.
  if grep -qE '<script>|<script [^>]*>[^<]' <<<"$(grep -v 'type="application/json"' <<<"$body")" || grep -qiE '<[^>]+[[:space:]]on[a-z]+="' <<<"$body"; then
    bad "$p → встроенный скрипт или on*= в разметке"
  else ok "$p"; fi
done

echo "== Старые адреса ведут в новые места (этап 7.2)"
for pair in "/debts?status=overdue|/clients/debts?status=overdue" "/dashboard/overview|/reports/income" "/sales|/reports/sales" \
            "/returns|/reports/returns" "/categories|/products/categories" "/products/create|/products?new=1" "/products/1/receive|/products/receive?add=1" \
            "/products/1/barcode|/barcodes?pick=1" "/products/4/barcode?copies=3|/barcodes?pick=4&n=3"; do
  from="${pair%%|*}"; to="${pair#*|}"
  res=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" "$BASE$from")
  [ "$res" = "302 $BASE$to" ] && ok "$from → $to" || bad "$from → $res (ожидалось 302 $to)"
done
page="$(curl -s -b "$JAR" "$BASE/products/categories")"
grep -q 'class="ui-tabs c-goods' <<<"$page" && grep -q 'href="/products/categories" aria-current="page"' <<<"$page" \
  && ok "«Категории» — вкладка раздела «Товары»" || bad "нет вкладок «Товаров» на /products/categories"
page="$(curl -s -b "$JAR" "$BASE/dashboard")"
n=$(grep -o 'class="snav snav--[a-z]*' <<<"$page" | sort -u | wc -l)
[ "$n" = "8" ] && ok "в меню владельца 8 разделов" || bad "в меню владельца $n разделов (ожидалось 8)"
grep -q 'class="phone-bar' <<<"$page" && grep -q 'id="menuToggle"' <<<"$page" && ok "нижняя панель телефона и «Ещё» на месте" || bad "нет нижней панели телефона"
grep -q 'alert-warning' <<<"$page" && bad "на главной остался жёлтый баннер" || ok "на главной нет жёлтых баннеров (смена — чип в шапке)"
grep -q 'class="ui-chip shell-shift' <<<"$page" && ok "чип смены в шапке" || bad "нет чипа смены"

echo "== Безопасность: заголовки и сеанс"
hdr="$(curl -s -D - -o /dev/null -b "$JAR" "$BASE/dashboard")"
grep -qi "content-security-policy:.*script-src 'self'.*object-src 'none'" <<<"$hdr" && ok "CSP: script-src 'self'; object-src 'none'" || bad "нет строгого CSP: $(grep -i content-security <<<"$hdr")"
st="$(curl -s -b "$JAR" "$BASE/session/status")"
grep -q '"ok":true' <<<"$st" && grep -q '"remaining":' <<<"$st" && ok "/session/status: $st" || bad "/session/status: $st"
st="$(curl -s -b "$JAR" "$BASE/session/ping")"
grep -q '"timeout":1800' <<<"$st" && ok "/session/ping: тайм-аут 30 мин" || bad "/session/ping: $st"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/session/status")
[ "$code" = "401" ] && ok "/session/status без входа → 401" || bad "/session/status без входа → $code"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/assets/js/app.js")
[ "$code" = "200" ] && ok "/assets/js/app.js отдаётся" || bad "/assets/js/app.js → $code"

echo "== Кассир: без возвратов, категорий, журнала и бэкапа"
CJAR="$(mktemp)"
CASH_LOGIN="${QARZ_SMOKE_CASHIER:-sardor}"
CASH_PASS="${QARZ_SMOKE_CASHIER_PASS:-demo1234}"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
code=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$CJAR" -c "$CJAR" \
  --data-urlencode "_csrf=$CTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login")
case "$code" in *dashboard*) ok "кассир вошёл";; *) bad "вход кассира: $code";; esac
for p in /reports/returns /reports/income /reports /sales/1/return /products/categories /settings/activity /settings/backup.sql /debts/mass /broadcast; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE$p")
  [ "$code" = "403" ] && ok "кассир GET $p → 403" || bad "кассир GET $p → $code (ожидалось 403)"
done
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/sales/create" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
for p in /sales/1/return /categories /settings/restore /settings/restore/rollback; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "name=x" "$BASE$p")
  [ "$code" = "403" ] && ok "кассир POST $p → 403" || bad "кассир POST $p → $code (ожидалось 403)"
done
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "direction=out" --data-urlencode "amount=1000" --data-urlencode "reason=expense" --data-urlencode "note=x" "$BASE/cash/move")
[ "$code" = "403" ] && ok "кассир не может выдать деньги из кассы (403)" || bad "кассир POST /cash/move out → $code (ожидалось 403)"
page="$(curl -s -b "$CJAR" "$BASE/cash")"
grep -q 'shift.history\|История смен' <<<"$page" && bad "кассиру видна история смен" || ok "кассиру не видна история смен"
page="$(curl -s -b "$CJAR" "$BASE/sales/create")"
grep -q '"canChangePrice":false' <<<"$page" && ok "«Новая продажа»: цена для кассира только для чтения" || bad "у кассира canChangePrice не false"
page="$(curl -s -b "$CJAR" "$BASE/dashboard")"
grep -q 'href="/reports/returns"\|href="/reports/income"' <<<"$page" && bad "кассиру видны «Возвраты» или «Деньги»" || ok "в меню кассира нет «Возвратов» и «Денег»"
grep -q 'class="snav snav--reports[^"]*" href\|href="/reports/sales" class="snav snav--reports' <<<"$page" && ok "«Отчёты» кассира открываются на «Чеках»" || bad "«Отчёты» кассира ведут не на /reports/sales"
page="$(curl -s -b "$CJAR" "$BASE/settings")"
grep -q 'SECRET\|bot_token" value="[^"]' <<<"$page" && bad "кассиру видны токены ботов" || ok "кассиру не видны токены ботов"

echo "== Права сотрудников выдаёт владелец (этап 7.8)"
CASH_ID="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT id FROM users WHERE username='$CASH_LOGIN'" 2>/dev/null | tr -d '\r')"
OWNER_ID="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT id FROM users WHERE username='$USER_LOGIN'" 2>/dev/null | tr -d '\r')"
LOG_FROM="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COALESCE(MAX(id),0) FROM activity_log" 2>/dev/null | tr -d '\r')"
DEFAULT_PERMS="sales.create labels.print clients.create cash.shift"
# Владелец сохраняет кассиру ровно этот список прав (набор «Своё» от кассира). Кассир при этом остаётся в программе.
setperms() {
  local args=() ab t
  t="$(csrf /settings)"
  for ab in "$@"; do args+=(--data-urlencode "perms[]=$ab"); done
  curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "preset=custom" \
    --data-urlencode "base_role=cashier" "${args[@]}" "$BASE/settings/users/$CASH_ID/permissions"
}
# Ответ кассиру: GET адреса или POST с токеном его же сеанса (POST — только безвредные: несуществующий номер или пустая сумма).
cash_code() {
  if [ "$1" = "GET" ]; then curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE$2"
  else
    local t; t="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/clients" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
    curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" --data-urlencode "_csrf=$t" --data-urlencode "direction=in" --data-urlencode "amount=0" --data-urlencode "reason=other" "$BASE$2"
  fi
}
page="$(curl -s -b "$JAR" "$BASE/settings?tab=staff&user=$CASH_ID")"
grep -q "action=\"/settings/users/$CASH_ID/permissions\"" <<<"$page" && [ "$(grep -o 'name="perms\[\]"' <<<"$page" | wc -l)" = "19" ] \
  && ok "экран «Сотрудники»: «Что может …», 19 переключателей" || bad "нет формы прав кассира на /settings?tab=staff"
grep -q 'staff-ownonly' <<<"$page" && ok "подпись «Только владелец, нельзя выдать»" || bad "нет подписи «только владелец»"
# право | метод | адрес. С правом — не 403 (страница 200, у POST — 302/404 без изменений), без права — 403.
for row in "sales.create|GET|/sales/create" "returns.manage|GET|/reports/returns" "products.receive|GET|/products/receive" \
           "products.manage|GET|/products/categories" "labels.print|GET|/barcodes" "labels.print|GET|/barcodes/print?p%5B1%5D=1" "labels.print|POST|/barcodes/settings" \
           "products.manage|POST|/barcodes/generate" "clients.create|GET|/clients/create" \
           "products.receive|GET|/products/receive/search?q=a" "products.receive|POST|/products/receive" "products.manage|POST|/categories/quick" \
           "products.manage|POST|/categories/999999/update" "products.manage|POST|/products" \
           "reports.view|GET|/reports" "debts.mass_remind|GET|/debts/mass" "clients.broadcast|GET|/broadcast" \
           "clients.delete|POST|/clients/999999/delete" "stock.move|POST|/products/999999/move" "cash.shift|POST|/cash/move" \
           "cash.pay_out|POST|/cash/payout/999999" "clients.create|POST|/clients/quick" \
           "clients.create|POST|/clients/999999/photo" "stock.move|POST|/products/stock/move" \
           "labels.print|POST|/settings/labels" "labels.print|GET|/settings/printer/test?kind=label"; do
  ab="${row%%|*}"; rest="${row#*|}"; method="${rest%%|*}"; path="${rest#*|}"
  others=""; for d in $DEFAULT_PERMS; do [ "$d" != "$ab" ] && others="$others $d"; done
  # shellcheck disable=SC2086
  setperms $others >/dev/null; without="$(cash_code "$method" "$path")"
  # shellcheck disable=SC2086
  setperms $others "$ab" >/dev/null; with="$(cash_code "$method" "$path")"
  if [ "$without" = "403" ] && [ "$with" != "403" ] && { [ "$method" = "POST" ] || [ "$with" = "200" ]; }; then ok "«$ab»: без права 403, выдано — $with ($method $path)"
  else bad "«$ab»: без права $without, с правом $with ($method $path)"; fi
done
# Права внутри страниц: закупка, цена, лимит, история смен, продажа сверх лимита.
# shellcheck disable=SC2086
setperms $DEFAULT_PERMS products.receive >/dev/null
page="$(curl -s -b "$CJAR" "$BASE/products/receive?add=1")$(curl -s -b "$CJAR" "$BASE/products/receive/search?q=200")"
grep -q 'data-cost-col\|"cost":\|name="purchase_price"' <<<"$page" && bad "закупка видна без products.view_cost" || ok "без «Видеть закупку» поля и цены закупки нет в HTML и поиске прихода"
# shellcheck disable=SC2086
setperms $DEFAULT_PERMS products.receive products.view_cost sales.change_price clients.credit_limit cash.history sales.exceed_limit >/dev/null
grep -q 'data-cost-col' <<<"$(curl -s -b "$CJAR" "$BASE/products/receive?add=1")" && grep -q '"cost":' <<<"$(curl -s -b "$CJAR" "$BASE/products/receive/search?q=200")" \
  && ok "выдали «Видеть закупку» — колонка закупки в приходе есть" || bad "нет закупки в приходе при products.view_cost"
page="$(curl -s -b "$CJAR" "$BASE/sales/create")"
grep -q '"canChangePrice":true' <<<"$page" && ok "выдали «Менять цену» — canChangePrice true" || bad "canChangePrice не true при sales.change_price"
grep -q 'over_limit_cashier\|только менеджер или владелец' <<<"$page" && bad "при sales.exceed_limit подсказка как кассиру" || ok "выдали «Сверх лимита» — подсказка менеджера"
grep -q 'name="credit_limit"' <<<"$(curl -s -b "$CJAR" "$BASE/clients/1/edit")" && ok "выдали «Лимит долга» — поле есть" || bad "нет поля лимита при clients.credit_limit"
grep -q 'История смен' <<<"$(curl -s -b "$CJAR" "$BASE/cash")" && ok "выдали «Прошлые смены» — история видна" || bad "нет истории смен при cash.history"
# «Только владелец» не выдаются даже прямым POST.
# shellcheck disable=SC2086
setperms $DEFAULT_PERMS staff.manage settings.manage backup.download backup.restore activity.view clients.telegram_reset >/dev/null
n="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM user_permissions WHERE user_id=$CASH_ID" 2>/dev/null | tr -d '\r')"
c1="$(cash_code GET /settings/backup.sql)"; c2="$(cash_code GET /settings/activity)"
[ "$n" = "0" ] && [ "$c1" = "403" ] && [ "$c2" = "403" ] && ok "«только владелец» прямым POST не выдаются (в базе 0 строк, бэкап и журнал 403)" || bad "только-владелец: строк $n, бэкап $c1, журнал $c2"
# Владелец не ограничивает сам себя.
t="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "preset=cashier" "$BASE/settings/users/$OWNER_ID/permissions"
n="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT CONCAT(role, ':', (SELECT COUNT(*) FROM user_permissions WHERE user_id=$OWNER_ID)) FROM users WHERE id=$OWNER_ID" 2>/dev/null | tr -d '\r')"
[ "$n" = "owner:0" ] && [ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/reports")" = "200" ] && ok "владелец не может ограничить себя (роль owner, отличий 0)" || bad "владелец ограничил себя: $n"
# Сотрудника не сделать владельцем через набор.
t="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "preset=owner" --data-urlencode "base_role=owner" "$BASE/settings/users/$CASH_ID/permissions"
role="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT role FROM users WHERE id=$CASH_ID" 2>/dev/null | tr -d '\r')"
[ "$role" = "cashier" ] && ok "набор «owner» не принимается — кассир остаётся кассиром" || bad "роль кассира стала $role"
# Кассир не может менять права.
code="$(cash_code POST "/settings/users/$CASH_ID/permissions")"
[ "$code" = "403" ] && ok "кассир POST /settings/users/…/permissions → 403" || bad "кассир меняет права: $code"
# Журнал и возврат к набору.
t="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "preset=cashier" --data-urlencode "base_role=cashier" --data-urlencode "reset=1" "$BASE/settings/users/$CASH_ID/permissions"
n="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM user_permissions WHERE user_id=$CASH_ID" 2>/dev/null | tr -d '\r')"
[ "$n" = "0" ] && [ "$(cash_code GET /reports/returns)" = "403" ] && ok "«Сбросить к «Кассир»» — отличий нет, возвраты снова 403" || bad "сброс к набору: строк $n"
logs="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM activity_log WHERE id > $LOG_FROM AND action='permissions_change' AND entity_id=$CASH_ID AND details LIKE '%+returns.manage%'" 2>/dev/null | tr -d '\r')"
[ "${logs:-0}" -ge 1 ] && ok "каждое изменение в журнале действий (кто, кому, что): $logs" || bad "в журнале нет изменений прав"
grep -q 'Права сотрудника изменены' <<<"$(curl -s -b "$JAR" "$BASE/settings/activity")" && ok "журнал показывает «Права сотрудника изменены»" || bad "в журнале нет подписи изменения прав"
docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "DELETE FROM activity_log WHERE id > $LOG_FROM AND action='permissions_change'" 2>/dev/null

echo "== Главная и режим скрытности (этап 7.3)"
PRIV_LOG_FROM="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM activity_log")"
# Свежий вход владельца: главная скрыта, даже если в другом сеансе суммы показаны.
OJAR="$(mktemp)"
t="$(curl -s -b "$OJAR" -c "$OJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$OJAR" -c "$OJAR" --data-urlencode "_csrf=$t" --data-urlencode "username=$USER_LOGIN" --data-urlencode "password=$USER_PASS" "$BASE/login"
page="$(curl -s -b "$OJAR" "$BASE/dashboard")"
main="$(sed -n '/<main/,/<\/main>/p' <<<"$page")"
grep -q 'data-amounts="hidden"' <<<"$page" && grep -q 'class="ui-veil' <<<"$main" && ! grep -q 'class="home-row"\|data-pay-plan' <<<"$main" \
  && ! grep -qE '[0-9]{1,3}( [0-9]{3})+' <<<"$main" && ok "после входа главная скрыта: «• • •», панель «Суммы и долги скрыты», ни сумм, ни должников" || bad "после входа главная не скрыта"
n=$(grep -o 'class="ui-act[ "]' <<<"$main" | wc -l)
[ "$n" = "5" ] && ok "5 плиток действий на месте и в скрытом режиме" || bad "плиток действий: $n (ожидалось 5)"
show_amounts "$OJAR"
page="$(curl -s -b "$OJAR" "$BASE/dashboard")"
grep -q 'data-amounts="shown"' <<<"$page" && grep -q 'class="home-row"' <<<"$page" && grep -q 'id="dueTab-late"' <<<"$page" && grep -q 'action="/privacy/hide"' <<<"$page" \
  && ok "«Показать»: суммы, «Кто должен заплатить» (Сегодня / Просрочили / На неделе), кнопка «Скрыть»" || bad "после «Показать» главная не открылась"
ids="$(sed -n '/id="duePanel-late"/,/id="duePanel-week"/p' <<<"$page" | grep -o 'href="/clients/[0-9]*"><b>' | sort)"
[ -n "$ids" ] && [ "$(uniq -d <<<"$ids" | wc -l)" = "0" ] && ok "«Просрочили»: одна строка на клиента ($(wc -l <<<"$ids") клиентов)" || bad "в «Просрочили» клиент повторяется или пусто"
grep -q 'data-amounts="shown"' <<<"$(curl -s -b "$OJAR" "$BASE/cash")" && ok "состояние в сеансе: другая страница тоже показана" || bad "показ не сохранился в сеансе"
t="$(curl -s -b "$OJAR" "$BASE/dashboard" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -b "$OJAR" -c "$OJAR" --data-urlencode "_csrf=$t" --data-urlencode "redirect=/dashboard" "$BASE/privacy/hide"
page="$(curl -s -b "$OJAR" "$BASE/clients/debts")"
grep -q 'data-amounts="hidden"' <<<"$page" && grep -q 'class="ui-veil' <<<"$page" && ! grep -q 'data-pay-plan' <<<"$page" && ok "«Скрыть»: «Долги» тоже скрыты (списка нет в HTML)" || bad "«Долги» не скрыты"
for p in /cash /reports /reports/income /reports/sales /reports/returns; do
  m="$(sed -n '/<main/,/<\/main>/p' <<<"$(curl -s -b "$OJAR" "$BASE$p")")"
  grep -qE '[0-9]{1,3}( [0-9]{3})+' <<<"$m" && bad "скрыто, но на $p есть суммы" || ok "скрыто: на $p сумм нет"
done
res=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$OJAR" "$BASE/reports/export.csv")
[ "$res" = "302 $BASE/reports" ] && ok "выгрузка CSV при скрытых суммах → назад в «Отчёты»" || bad "export.csv при скрытии: $res"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$OJAR" "$BASE/dashboard/chart-data?period=week")" = "403" ] && ok "данные графика при скрытии → 403" || bad "chart-data при скрытии отдаётся"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$OJAR" "$BASE/privacy/show")
{ [ "$code" = "404" ] || [ "$code" = "405" ]; } && ok "GET /privacy/show не показывает суммы ($code)" || bad "GET /privacy/show → $code"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$OJAR" --data-urlencode "_csrf=bad" "$BASE/privacy/show")
grep -q 'data-amounts="hidden"' <<<"$(curl -s -b "$OJAR" "$BASE/dashboard")" && ok "POST /privacy/show без верного CSRF не показывает ($code)" || bad "показ без CSRF"
rm -f "$OJAR"
# Настройка «Скрытие сумм» — только владелец; «только по паролю владельца» и право «Видеть суммы без PIN».
page="$(curl -s -b "$JAR" "$BASE/settings?tab=privacy")"
grep -q 'action="/settings/privacy"' <<<"$page" && grep -q 'name="autohide" value="2" checked' <<<"$page" && ! grep -q 'name="require_pin" value="1" checked' <<<"$page" \
  && ok "«Настройки» → «Скрытие сумм»: по умолчанию 2 мин, пароль владельца выкл." || bad "нет вкладки «Скрытие сумм» или не те значения по умолчанию"
[ "$(cash_code POST /settings/privacy)" = "403" ] && ok "кассир POST /settings/privacy → 403" || bad "кассир меняет настройку скрытия"
t="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "autohide=5" --data-urlencode "require_pin=1" "$BASE/settings/privacy"
[ "$(qsql0 "SELECT GROUP_CONCAT(setting_value ORDER BY setting_key) FROM app_settings WHERE setting_key IN ('privacy_autohide_minutes','privacy_require_pin')")" = "5,1" ] \
  && ok "владелец включил «только по паролю владельца» и 5 мин" || bad "настройка скрытия не сохранилась"
cash_show() {
  local t; t="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/dashboard" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
  if [ -n "${1:-}" ]; then
    MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$t" --data-urlencode "redirect=/dashboard" --data-urlencode "pin=$1" "$BASE/privacy/show"
  else
    MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$t" --data-urlencode "redirect=/dashboard" "$BASE/privacy/show"
  fi
  curl -s -b "$CJAR" "$BASE/dashboard" | grep -o 'data-amounts="[a-z]*"'
}
cash_hide() {
  local t; t="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/dashboard" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
  curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$t" "$BASE/privacy/hide"
}
cash_hide
grep -q 'data-pin-open="privacyPin"' <<<"$(curl -s -b "$CJAR" "$BASE/dashboard")" && ok "кассиру «Показать» открывает окно «Пароль владельца»" || bad "у кассира нет окна пароля владельца"
[ "$(cash_show)" = 'data-amounts="hidden"' ] && ok "кассир без пароля владельца — суммы не показываются" || bad "кассир показал суммы без пароля"
[ "$(cash_show "$CASH_PASS")" = 'data-amounts="hidden"' ] && ok "свой пароль кассира не подходит" || bad "пароль кассира открыл суммы"
[ "$(cash_show "$USER_PASS")" = 'data-amounts="shown"' ] && ok "пароль владельца — суммы показаны" || bad "пароль владельца не подошёл"
cash_hide
# shellcheck disable=SC2086
setperms $DEFAULT_PERMS hide.show_without_pin >/dev/null
[ "$(cash_show)" = 'data-amounts="shown"' ] && ok "выдали «Видеть суммы без пароля владельца» — кассир показывает без пароля" || bad "право hide.show_without_pin не действует"
cash_hide
# shellcheck disable=SC2086
setperms $DEFAULT_PERMS >/dev/null
[ "$(cash_show)" = 'data-amounts="hidden"' ] && ok "отобрали право — снова нужен пароль владельца" || bad "после отзыва права кассир показывает без пароля"
t="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "autohide=2" "$BASE/settings/privacy"
[ "$(cash_show)" = 'data-amounts="shown"' ] && ok "«только по паролю» выключили — кассир показывает сам" || bad "кассир не показывает при выключенной настройке"
cash_hide
qsql0 "DELETE FROM app_settings WHERE setting_key IN ('privacy_autohide_minutes','privacy_require_pin')"
t="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "preset=cashier" --data-urlencode "base_role=cashier" --data-urlencode "reset=1" "$BASE/settings/users/$CASH_ID/permissions"
qsql0 "DELETE FROM activity_log WHERE id > $PRIV_LOG_FROM AND (action IN ('permissions_change','login','logout') OR (action='update' AND details LIKE 'privacy_%'))"
[ "$(qsql0 "SELECT COUNT(*) FROM app_settings WHERE setting_key LIKE 'privacy_%'")" = "0" ] && [ "$(qsql0 "SELECT COUNT(*) FROM user_permissions WHERE user_id=$CASH_ID")" = "0" ] \
  && ok "уборка: настройки скрытия и права кассира — как были" || bad "после блока 7.3 остались следы"

echo "== Фото клиентов только после входа (этап 5.5)"
qsql() { docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "$1" 2>/dev/null | tr -d '\r'; }
PHOTO="$(qsql "SELECT photo FROM clients WHERE photo LIKE '/uploads/clients/%' AND branch_id=1 ORDER BY id LIMIT 1")"
if [ -z "$PHOTO" ]; then bad "в демо-базе нет клиента с фото"; else
  code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE$PHOTO")
  [ "$code" = "403" ] && ok "фото клиента без входа → 403" || bad "фото клиента без входа → $code (ожидалось 403)"
  hdr="$(curl -s -D - -o /dev/null -b "$JAR" "$BASE$PHOTO" | tr -d '\r')"
  grep -q '^HTTP/[0-9.]* 200' <<<"$hdr" && grep -qi '^content-type: image/jpeg' <<<"$hdr" && ok "владельцу фото отдаётся (200, image/jpeg)" || bad "владелец не получил фото: $(head -1 <<<"$hdr")"
  grep -qi '^x-content-type-options: nosniff' <<<"$hdr" && grep -qi '^cache-control: private, no-cache' <<<"$hdr" \
    && ok "заголовки фото: nosniff, Cache-Control: private, no-cache" || bad "заголовки фото: $(grep -iE '^(x-content|cache-control)' <<<"$hdr" | tr '\n' ' ')"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE$PHOTO")
  [ "$code" = "200" ] && ok "кассиру своего филиала фото отдаётся" || bad "кассир своего филиала → $code"
  # Кассира временно переводим в другой филиал: филиал сеанса берётся из базы на каждом запросе (аудит 5.4).
  qsql "INSERT IGNORE INTO branches (id, name) VALUES (9905, 'Smoke filial')"
  qsql "UPDATE users SET branch_id=9905 WHERE username='$CASH_LOGIN'"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE$PHOTO")
  [ "$code" = "404" ] && ok "кассиру чужого филиала фото не отдаётся (404)" || bad "кассир чужого филиала → $code (ожидалось 404)"
  qsql "UPDATE users SET branch_id=1 WHERE username='$CASH_LOGIN'"
  qsql "DELETE FROM branches WHERE id=9905"
  [ "$(qsql "SELECT branch_id FROM users WHERE username='$CASH_LOGIN'")" = "1" ] && ok "кассир возвращён в свой филиал" || bad "кассир не возвращён в филиал 1"
  [ -f "storage/uploads/clients/$(basename "$PHOTO")" ] && [ ! -e "public/uploads/clients/$(basename "$PHOTO")" ] \
    && ok "файл фото лежит в storage/uploads/clients, не в public/" || bad "файл фото не перенесён из public/"
  # Файл, оставшийся в старой публичной папке, веб-сервер (scripts/router.php) напрямую не отдаёт.
  LEFT="smoke_left_$$.jpg"
  cp "storage/uploads/clients/$(basename "$PHOTO")" "public/uploads/clients/$LEFT"
  code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/uploads/clients/$LEFT")
  [ "$code" = "403" ] && ok "файл в public/uploads/clients без входа → 403" || bad "файл в public/uploads/clients без входа → $code"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/uploads/clients/$LEFT")
  [ "$code" = "404" ] && ok "фото, не привязанное к клиенту, не отдаётся и после входа (404)" || bad "непривязанное фото → $code"
  rm -f "public/uploads/clients/$LEFT"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/uploads/clients/..%2F..%2Fconfig%2Fconfig.php")
  [ "$code" = "404" ] && ok "путь с ../ в имени фото → 404" || bad "путь с ../ → $code"
fi
PPHOTO="$(qsql "SELECT photo FROM products WHERE photo IS NOT NULL ORDER BY id LIMIT 1")"
if [ -n "$PPHOTO" ]; then
  code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE$PPHOTO")
  [ "$code" = "200" ] && ok "фото товара по-прежнему открывается без входа" || bad "фото товара → $code"
fi

echo "== Отключённый сотрудник выходит сразу (аудит 5.4)"
CASH_ID="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT id FROM users WHERE username='$CASH_LOGIN'" 2>/dev/null | tr -d '\r')"
TOKEN="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" "$BASE/settings/users/$CASH_ID/toggle"
code=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$CJAR" -c "$CJAR" "$BASE/dashboard")
case "$code" in *login*) ok "кассира отключили — открытый сеанс завершён ($code)";; *) bad "отключённый кассир остался в программе: $code";; esac
TOKEN="$(csrf /settings)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" "$BASE/settings/users/$CASH_ID/toggle"
active="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT is_active FROM users WHERE id=$CASH_ID" 2>/dev/null | tr -d '\r')"
[ "$active" = "1" ] && ok "кассир снова включён" || bad "кассир не включён обратно: $active"
rm -f "$CJAR"

echo "== Продажа в долг (клиент 1, товар 1, 1 шт.)"
TOKEN="$(csrf /sales/create)"
PRICE="$(curl -s -b "$JAR" "$BASE/products/search?q=" | grep -o '"id":1,[^}]*' | grep -o '"sale_price":"[0-9.]*"' | head -1 | grep -o '[0-9.]*')"
[ -z "$PRICE" ] && PRICE=100000
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" \
  --data-urlencode "_csrf=$TOKEN" --data-urlencode "client_id=1" --data-urlencode "months=3" --data-urlencode "down_payment=0" \
  --data-urlencode "cart_json=[{\"product_id\":1,\"quantity\":1,\"unit_price\":\"$PRICE\",\"payment_method\":\"installment\"}]" "$BASE/sales")
SALE_ID="$(grep -o 'sales/[0-9]*' <<<"$loc" | grep -o '[0-9]*')"
if [ -n "$SALE_ID" ]; then ok "продажа №$SALE_ID на $PRICE"; else bad "продажа не создана (ответ: $loc)"; fi

if [ -n "$SALE_ID" ]; then
  echo "== Уведомление о продаже в долг со страницы чека (этап 5.3)"
  body="$(curl -s -b "$JAR" -c "$JAR" "$BASE/sales/$SALE_ID/receipt")"
  grep -q 'src="/assets/js/beacon.js"' <<<"$body" && ok "на чеке подключён beacon.js" || bad "на чеке нет beacon.js — уведомление не уйдёт"
  BTOKEN="$(grep -o 'data-beacon="[^"]*"><input type="hidden" name="_csrf" value="[^"]*"' <<<"$body" | sed 's/.*value="//;s/"$//')"
  [ -n "$BTOKEN" ] && ok "в элементе data-beacon есть CSRF-токен" || bad "у data-beacon на чеке нет CSRF-токена"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -X POST "$BASE/sales/$SALE_ID/notify")
  [ "$code" = "419" ] && ok "POST /sales/$SALE_ID/notify без токена → 419" || bad "notify без токена → $code (ожидалось 419)"
  # Если бот настроен, принятый notify шлёт НАСТОЯЩЕЕ сообщение клиенту и персоналу. Поэтому при настроенном
  # боте эта часть идёт только с флагом:  QARZ_SMOKE_TELEGRAM=1 bash tests/smoke.sh
  BOTS="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM app_settings WHERE setting_key IN ('telegram_client_bot_token','telegram_staff_bot_token','telegram_bot_token') AND COALESCE(setting_value,'') <> ''" 2>/dev/null | tr -d '\r')"
  if [ "${BOTS:-0}" != "0" ] && [ "${QARZ_SMOKE_TELEGRAM:-0}" != "1" ]; then
    echo "  [SKIP] бот настроен — notify с отправкой не вызывается (QARZ_SMOKE_TELEGRAM=1 — проверить с настоящей отправкой)"
  else
    r1="$(curl -s -b "$JAR" --data-urlencode "_csrf=$BTOKEN" "$BASE/sales/$SALE_ID/notify")"
    grep -q '"ok":true' <<<"$r1" && ok "notify с токеном принят: $r1" || bad "notify с токеном: $r1"
    r2="$(curl -s -b "$JAR" --data-urlencode "_csrf=$BTOKEN" "$BASE/sales/$SALE_ID/notify")"
    grep -q '"skipped":true' <<<"$r2" && ok "повтор (обновили страницу) не отправляется: $r2" || bad "повтор notify: $r2"
  fi
fi

if [ -n "$SALE_ID" ]; then
  PLAN_ID="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT id FROM installment_plans WHERE sale_id=$SALE_ID" 2>/dev/null | tr -d '\r')"
  echo "== Платёж 10 000 по плану №$PLAN_ID"
  show_amounts "$JAR"   # после продажи главная и «Долги» снова скрыты (этап 7.3)
  page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/clients/debts")"
  TOKEN="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
  ONCE="$(grep -o 'name="_once" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
  [ -n "$ONCE" ] && ok "в окне платежа есть одноразовый ключ формы" || bad "в окне платежа нет _once"
  loc=$(MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_once=$ONCE" \
    --data-urlencode "_csrf=$TOKEN" --data-urlencode "amount=10 000" --data-urlencode "payment_method=cash" --data-urlencode "redirect=/clients/debts" "$BASE/debts/$PLAN_ID/pay")
  case "$loc" in *paid_plan=$PLAN_ID*) ok "платёж принят";; *) bad "платёж: $loc";; esac
  # Та же форма ещё раз (обрыв сети, «Назад» + отправить) — второй платёж не записывается (аудит 5.4).
  loc=$(MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_once=$ONCE" \
    --data-urlencode "_csrf=$TOKEN" --data-urlencode "amount=10 000" --data-urlencode "payment_method=cash" --data-urlencode "redirect=/clients/debts" "$BASE/debts/$PLAN_ID/pay")
  case "$loc" in *paid_plan=*) bad "повтор формы платежа снова провёл платёж";; */debts*) ok "повтор той же формы платежа не проведён";; *) bad "повтор формы: $loc";; esac
  paid="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COALESCE(SUM(amount),0) FROM installment_payments WHERE plan_id=$PLAN_ID" 2>/dev/null | tr -d '\r')"
  [ "${paid%.*}" = "10000" ] && ok "в базе платёж 10000" || bad "в базе платежей: $paid"

  echo "== Возврат товара"
  ITEM_ID="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT id FROM sale_items WHERE sale_id=$SALE_ID" 2>/dev/null | tr -d '\r')"
  TOKEN="$(csrf "/sales/$SALE_ID/return")"
  loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" \
    --data-urlencode "_csrf=$TOKEN" --data-urlencode "sale_item_id=$ITEM_ID" --data-urlencode "quantity=1" --data-urlencode "reason=smoke" "$BASE/sales/$SALE_ID/return")
  case "$loc" in *receipt*) ok "возврат оформлен";; *) bad "возврат: $loc";; esac
  status="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT status FROM installment_plans WHERE id=$PLAN_ID" 2>/dev/null | tr -d '\r')"
  # Вернули всё, что было «в долг» → план «cancelled»; уже уплаченные 10 000 выдаются клиенту из кассы.
  [ "$status" = "cancelled" ] && ok "план закрыт после возврата (cancelled)" || bad "статус плана после возврата: $status"
  sql() { docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "$1" 2>/dev/null | tr -d '\r'; }
  refund="$(sql "SELECT CONCAT(FLOOR(r.refund_amount), ' ', r.refund_method) FROM returns r WHERE r.sale_item_id=$ITEM_ID")"
  [ "$refund" = "10000 cash" ] && ok "переплата 10 000 выдана клиенту наличными (returns)" || bad "returns.refund: $refund"
  moved="$(sql "SELECT FLOOR(SUM(amount)) FROM cash_movements WHERE sale_id=$SALE_ID")"
  [ "$moved" = "0" ] && ok "журнал денег по чеку: +10 000 платёж − 10 000 выдача = 0" || bad "журнал денег по чеку: $moved"
  total="$(sql "SELECT FLOOR(total_amount) FROM sales WHERE id=$SALE_ID")"
  [ "$total" = "${PRICE%.*}" ] && ok "исходная продажа не переписана ($total)" || bad "sales.total_amount после возврата: $total (ожидалось ${PRICE%.*})"
  rows="$(sql "SELECT COUNT(*) FROM installment_schedule WHERE plan_id=$PLAN_ID")"
  [ "$rows" = "3" ] && ok "у плана был график из 3 платежей" || bad "строк графика: $rows"
fi

echo "== Лимит долга и надёжность"
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "credit_limit_default=1 000" "$BASE/settings/shop"
lim="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT setting_value FROM app_settings WHERE setting_key='credit_limit_default'" 2>/dev/null | tr -d '\r')"
[ "${lim%.*}" = "1000" ] && ok "общий лимит сохранён (1 000)" || bad "общий лимит: '$lim'"
js="$(curl -s -b "$JAR" "$BASE/clients/search?q=")"
grep -q '"grade":' <<<"$js" && grep -q '"credit_limit":1000' <<<"$js" && ok "поиск клиента на кассе: надёжность и лимит" || bad "в поиске клиента нет grade/credit_limit: ${js:0:200}"
CJAR="$(mktemp)"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/sales/create" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
body="$(curl -s -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "client_id=1" --data-urlencode "months=3" --data-urlencode "down_payment=0"   --data-urlencode "cart_json=[{\"product_id\":1,\"quantity\":1,\"payment_method\":\"installment\"}]" "$BASE/sales")"
grep -q 'больше его лимита' <<<"$body" && ok "кассир: продажа сверх лимита отклонена" || bad "кассир продал сверх лимита"
rm -f "$CJAR"
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "credit_limit_default=" "$BASE/settings/shop"

echo "== Касса: смена, внесение, X- и Z-отчёт"
sql() { docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "$1" 2>/dev/null | tr -d '
'; }
OPEN_SHIFT="$(sql "SELECT id FROM cash_shifts WHERE branch_id=1 AND closed_at IS NULL LIMIT 1")"
if [ -n "$OPEN_SHIFT" ]; then
  ok "смена №$OPEN_SHIFT уже открыта — её не трогаем"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/cash/shifts/$OPEN_SHIFT")
  [ "$code" = "200" ] && ok "X-отчёт открытой смены" || bad "X-отчёт → $code"
else
  TOKEN="$(csrf /cash)"
  curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "opening_cash=50 000" "$BASE/cash/open"
  SHIFT="$(sql "SELECT id FROM cash_shifts WHERE branch_id=1 AND closed_at IS NULL LIMIT 1")"
  [ -n "$SHIFT" ] && ok "смена №$SHIFT открыта" || bad "смена не открылась"
  TOKEN="$(csrf /cash)"
  curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "direction=in" --data-urlencode "amount=1 000" --data-urlencode "reason=change" "$BASE/cash/move"
  TOKEN="$(csrf /cash)"
  curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "direction=out" --data-urlencode "amount=500" --data-urlencode "reason=expense" --data-urlencode "note=smoke" "$BASE/cash/move"
  moved="$(sql "SELECT FLOOR(SUM(amount)) FROM cash_movements WHERE shift_id=$SHIFT")"
  [ "$moved" = "500" ] && ok "в смене: +1 000 внесено, −500 выдано" || bad "движения смены: $moved"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/cash/shifts/$SHIFT")
  [ "$code" = "200" ] && ok "X-отчёт открытой смены" || bad "X-отчёт → $code"
  TOKEN="$(csrf /cash)"
  loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "counted_cash=50 500" "$BASE/cash/close")
  case "$loc" in *cash/shifts/$SHIFT*) ok "смена закрыта → Z-отчёт";; *) bad "закрытие смены: $loc";; esac
  diff="$(sql "SELECT FLOOR(difference) FROM cash_shifts WHERE id=$SHIFT")"
  [ "$diff" = "0" ] && ok "Z: ожидалось 50 500, насчитано 50 500, разница 0" || bad "разница смены: $diff"
  body="$(curl -s -b "$JAR" "$BASE/cash/shifts/$SHIFT")"
  grep -q 'Z-' <<<"$body" && ok "Z-отчёт открывается" || bad "Z-отчёт не открылся"
fi

echo "== Печать: график и договор (58/80/A4)"
PLAN_SALE="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT sale_id FROM installment_plans ORDER BY id LIMIT 1" 2>/dev/null | tr -d '\r')"
for p in "/sales/$PLAN_SALE/schedule" "/sales/$PLAN_SALE/contract" "/sales/$PLAN_SALE/contract?lang=uz" "/sales/$PLAN_SALE/receipt"; do
  body="$(curl -s -b "$JAR" -w '\n%{http_code}' "$BASE$p")"
  code="${body##*$'\n'}"
  if [ "$code" != "200" ]; then bad "$p → $code"; continue; fi
  if grep -qiE '(Fatal error|Warning:|Notice:|Deprecated:)' <<<"$body"; then bad "$p → PHP-ошибка"; continue; fi
  if grep -qE '<script>|<script [^>]*>[^<]' <<<"$(grep -v 'type="application/json"' <<<"$body")"; then bad "$p → встроенный скрипт"; continue; fi
  grep -q 'data-print-doc' <<<"$body" && ok "$p — с выбором бумаги" || bad "$p — нет выбора формата печати"
done
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/sales/999999/contract")
[ "$code" = "404" ] && ok "договор несуществующей продажи → 404" || bad "договор несуществующей продажи → $code"

echo "== Z-отчёт на чековой ленте (этап 5.2)"
ZSHIFT="$(sql "SELECT id FROM cash_shifts WHERE closed_at IS NOT NULL ORDER BY id DESC LIMIT 1")"
# Смена уже была открыта (её не трогаем, закрытых нет) — та же печатная страница X-отчёта.
[ -z "$ZSHIFT" ] && ZSHIFT="${OPEN_SHIFT:-}"
if [ -z "$ZSHIFT" ]; then bad "нет смены для Z-отчёта"; else
  body="$(curl -s -b "$JAR" -w '\n%{http_code}' "$BASE/cash/shifts/$ZSHIFT")"
  code="${body##*$'\n'}"
  [ "$code" = "200" ] && ok "Z-отчёт смены №$ZSHIFT → 200" || bad "Z-отчёт → $code"
  grep -qiE '(Fatal error|Warning:|Notice:|Deprecated:)' <<<"$body" && bad "Z-отчёт → PHP-ошибка"
  grep -q 'data-print-doc="zreport"' <<<"$body" && grep -q 'value="58"' <<<"$body" && grep -q 'value="80"' <<<"$body" \
    && grep -q '/assets/js/print-format.js' <<<"$body" && grep -q '/assets/css/print.css' <<<"$body" \
    && ok "Z-отчёт: выбор бумаги Авто/58/80/A4" || bad "Z-отчёт без выбора формата бумаги"
  grep -q 'class="print-doc z-doc"' <<<"$body" && ! grep -q 'class="sidebar' <<<"$body" && ok "Z-отчёт — печатный документ без меню" || bad "Z-отчёт: не печатная страница"
fi

echo "== Свой текст договора (этап 5.2)"
CJAR="$(mktemp)"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/sales/create" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "contract_template_ru=взлом" "$BASE/settings/shop")
[ "$code" = "403" ] && ok "кассир POST /settings/shop → 403" || bad "кассир POST /settings/shop → $code"
[ -z "$(sql "SELECT IFNULL(setting_value, '') FROM app_settings WHERE setting_key='contract_template_ru'")" ] && ok "текст договора кассиром не изменён" || bad "кассир изменил текст договора"
curl -s -b "$CJAR" "$BASE/settings" | grep -q 'contract_template_ru' && bad "кассир видит поле текста договора" || ok "кассир не видит поле текста договора"
rm -f "$CJAR"
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "credit_limit_default=" \
  --data-urlencode "contract_template_ru=Smoke-dogovor <b>bold</b> {client} chek {receipt}" "$BASE/settings/shop"
# Латиницей: Git Bash на Windows передаёт кириллицу из аргументов curl не в UTF-8.
body="$(curl -s -b "$JAR" "$BASE/sales/$PLAN_SALE/contract?lang=ru")"
grep -q 'Smoke-dogovor &lt;b&gt;bold&lt;/b&gt;' <<<"$body" && ! grep -q '<b>bold' <<<"$body" && ok "договор по своему тексту, HTML экранирован" || bad "свой текст договора не напечатан или не экранирован"
grep -q 'doc-custom' <<<"$body" && ! grep -q '{client}' <<<"$body" && ok "подстановки заменены" || bad "подстановки не заменены"
curl -s -b "$JAR" "$BASE/sales/$PLAN_SALE/contract?lang=uz" | grep -q 'doc-custom' && bad "узбекский договор взял русский текст" || ok "узбекский — по умолчанию"
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "credit_limit_default=" --data-urlencode "contract_template_ru=" "$BASE/settings/shop"
[ -z "$(sql "SELECT IFNULL(setting_value, '') FROM app_settings WHERE setting_key='contract_template_ru'")" ] && ! curl -s -b "$JAR" "$BASE/sales/$PLAN_SALE/contract" | grep -q 'doc-custom' \
  && ok "пустое поле — снова текст по умолчанию" || bad "текст договора не сбросился"

echo "== White-label: название и логотип магазина (этап 6)"
SHOP="$(sql "SELECT IFNULL((SELECT setting_value FROM app_settings WHERE setting_key='shop_name'), '')")"
[ -z "$SHOP" ] && SHOP="ShopBase"
OLD_LOGO="$(sql "SELECT IFNULL((SELECT setting_value FROM app_settings WHERE setting_key='shop_logo'), '')")"
curl -s "$BASE/login" | grep -q "<title>.* — $SHOP</title>" && ok "страница входа: «$SHOP» в заголовке" || bad "страница входа без названия магазина «$SHOP»"
man="$(curl -s "$BASE/manifest.json")"
grep -q "\"name\":\"$SHOP\"" <<<"$man" && ok "/manifest.json: name = «$SHOP»" || bad "/manifest.json: $man"
curl -s -b "$JAR" "$BASE/dashboard" | grep -q "class=\"brand-name\">$SHOP<" && ok "шапка: название магазина" || bad "в шапке нет названия магазина"
# Относительный путь: curl в Git Bash (Windows) не видит /tmp/… внутри -F "@файл".
LOGO_TMP="$(mktemp -d ./.smoke_logo.XXXXXX)"
docker compose exec -T app php -r '$i=imagecreatetruecolor(300,100);imagefilledrectangle($i,0,0,300,100,imagecolorallocate($i,30,110,70));imagepng($i);' > "$LOGO_TMP/logo.png"
printf '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="50" height="50"/></svg>' > "$LOGO_TMP/logo.svg"
TOKEN="$(csrf "/settings?tab=shop")"
page="$(curl -s -L -b "$JAR" -c "$JAR" --form-string "_csrf=$TOKEN" -F "shop_logo=@$LOGO_TMP/logo.svg;type=image/svg+xml" "$BASE/settings/shop")"
grep -q "SVG не принимается" <<<"$page" && ok "SVG: понятное сообщение об ошибке" || bad "SVG: нет сообщения об отказе"
[ "$(sql "SELECT IFNULL((SELECT setting_value FROM app_settings WHERE setting_key='shop_logo'), '')")" = "$OLD_LOGO" ] && ok "SVG-логотип отклонён, прежний логотип на месте" || bad "SVG-логотип принят"
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --form-string "_csrf=$TOKEN" -F "shop_logo=@$LOGO_TMP/logo.png;type=image/png" "$BASE/settings/shop"
NEW_LOGO="$(sql "SELECT IFNULL((SELECT setting_value FROM app_settings WHERE setting_key='shop_logo'), '')")"
case "$NEW_LOGO" in /uploads/brand/logo_*.png) ok "PNG-логотип загружен: $NEW_LOGO";; *) bad "логотип не загрузился: '$NEW_LOGO'";; esac
ct="$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE$NEW_LOGO")"
case "$ct" in "200 image/png"*) ok "логотип отдаётся: $ct";; *) bad "логотип $NEW_LOGO → $ct";; esac
curl -s -b "$JAR" "$BASE/dashboard" | grep -q "rel=\"icon\" type=\"image/png\" href=\"$NEW_LOGO\"" && ok "favicon = логотип магазина" || bad "favicon не сменился"
curl -s -b "$JAR" "$BASE/sales/1/receipt" | grep -q "class=\"receipt-logo\"" && ok "чек: логотип магазина" || bad "на чеке нет логотипа"
echo "== Этап 7.10: значок и название магазина для Windows (brand/shop.ico, brand.json)"
# Файлы пишет программа при сохранении «Магазин и логотип»: в Docker — storage/brand (в Windows лаунчер задаёт QARZ_BRAND_DIR).
brand_php() { docker compose exec -T app php -r "require 'app/autoload.php'; $1" 2>/dev/null | tr -d '\r'; }
ico="$(brand_php '$f = App\Services\BrandIcon::parse((string) @file_get_contents("storage/brand/shop.ico")); echo $f === null ? "bad" : implode(",", array_map(fn($x) => $x[0], $f));')"
[ "$ico" = "16,24,32,48,64,256" ] && ok "сохранили PNG-логотип → brand/shop.ico: валидный ICO, 6 кадров ($ico)" || bad "brand/shop.ico: '$ico'"
bj="$(brand_php '$j = json_decode((string) @file_get_contents("storage/brand/brand.json"), true); echo is_array($j) ? ($j["custom"] ? "1" : "0") . "|" . $j["name"] . "|" . $j["icon"] . "|" . $j["fingerprint"] : "none";')"
FP1="${bj##*|}"
case "$bj" in "1|$SHOP|shop.ico|"?*) ok "brand.json: название «$SHOP», значок shop.ico, отпечаток $FP1";; *) bad "brand.json: '$bj'";; esac
# Название (латиницей: кириллица в аргументах curl из Git Bash портится) — отпечаток меняется, ярлык без запрещённых символов.
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode 'shop_name=Smoke: Shop/Test*' --data-urlencode "brand_shortcuts=0" "$BASE/settings/shop"
bj2="$(brand_php '$j = json_decode((string) @file_get_contents("storage/brand/brand.json"), true); echo $j["name"] . "|" . $j["shortcut"] . "|" . ($j["shortcuts"] ? "on" : "off") . "|" . $j["fingerprint"];')"
[ "${bj2%|*}" = "Smoke: Shop/Test*|Smoke Shop Test|off" ] && [ "${bj2##*|}" != "$FP1" ] && ok "новое название → brand.json обновлён, имя ярлыка «Smoke Shop Test», выключатель ярлыков сохранён, отпечаток другой" || bad "brand.json после смены названия: '$bj2'"
# Убрали логотип → квадрат с инициалами в шапке, на входе и в значке Windows.
TOKEN="$(csrf "/settings?tab=shop")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "shop_logo_remove=1" --data-urlencode "brand_shortcuts=1" "$BASE/settings/shop"
curl -s "$BASE/login" | grep -q 'src="/brand/mark.svg?v=' && ok "без логотипа на входе — квадрат с инициалами (/brand/mark.svg)" || bad "на входе нет квадрата с инициалами"
mk="$(curl -s -D - "$BASE/brand/mark.svg?v=1" | tr -d '\r')"
grep -q '^Content-Type: image/svg+xml' <<<"$mk" && grep -q "default-src 'none'" <<<"$mk" && grep -q '>ST</text>' <<<"$mk" && ok "/brand/mark.svg: SVG без входа, инициалы «ST», CSP default-src 'none'" || bad "/brand/mark.svg: $(head -c 300 <<<"$mk")"
grep -q '<script\|onload' <<<"$mk" && bad "в mark.svg есть скрипт" || ok "в mark.svg нет скриптов"
bj3="$(brand_php '$j = json_decode((string) @file_get_contents("storage/brand/brand.json"), true); $f = App\Services\BrandIcon::parse((string) @file_get_contents("storage/brand/shop.ico")); echo $j["icon"] . "|" . ($j["shortcuts"] ? "on" : "off") . "|" . ($f === null ? 0 : count($f));')"
[ "$bj3" = "shop.ico|on|6" ] && ok "без логотипа brand/shop.ico — из инициалов (6 кадров), ярлыки снова включены" || bad "без логотипа: '$bj3'"
curl -s -b "$JAR" "$BASE/settings?tab=shop" | grep -q 'data-bp-name' && ok "«Магазин и логотип»: форма с предпросмотром" || bad "нет предпросмотра на «Магазин и логотип»"

# Возвращаем демо-логотип, загруженный файл удаляем.
# Название — как было (7.10), файлы для Windows в Docker убираем (в демо их нет).
if [ "$SHOP" = "ShopBase" ]; then sql "DELETE FROM app_settings WHERE setting_key IN ('shop_name','brand_shortcuts')"; else sql "UPDATE app_settings SET setting_value='$SHOP' WHERE setting_key='shop_name'"; sql "DELETE FROM app_settings WHERE setting_key='brand_shortcuts'"; fi
docker compose exec -T app rm -rf storage/brand
if [ -n "$OLD_LOGO" ]; then sql "UPDATE app_settings SET setting_value='$OLD_LOGO' WHERE setting_key='shop_logo'"; else sql "DELETE FROM app_settings WHERE setting_key='shop_logo'"; fi
case "$NEW_LOGO" in /uploads/brand/logo_*.png) docker compose exec -T app rm -f "public$NEW_LOGO";; esac
rm -rf "$LOGO_TMP"

echo "== Тема: светлая по умолчанию, тёмная — только выбором, печать всегда светлая (этап 7.1)"
qsql "UPDATE users SET theme='light' WHERE username='$USER_LOGIN'"
html_theme() { curl -s -b "$JAR" -c "$JAR" "$BASE$1" | grep -o '<html[^>]*>' | head -1; }
case "$(html_theme /dashboard)" in *data-theme*) bad "новый вход: тема не светлая";; *) ok "по умолчанию светлая (нет data-theme)";; esac
grep -q "@media[^{]*prefers-color-scheme" public/assets/css/app.css && bad "app.css смотрит на тему Windows (prefers-color-scheme)" || ok "app.css не смотрит на тему Windows"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "theme=dark" "$BASE/settings/theme")
[ "$(qsql "SELECT theme FROM users WHERE username='$USER_LOGIN'")" = "light" ] && ok "без CSRF тема не меняется ($code)" || bad "тема сменилась без CSRF"
TOKEN="$(csrf /dashboard)"
# MSYS2_ARG_CONV_EXCL: Git Bash иначе превращает «redirect=/clients» в путь Windows (C:/Program Files/Git/clients).
loc=$(MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" \
  --data-urlencode "theme=dark" --data-urlencode "redirect=/clients" "$BASE/settings/theme")
case "$loc" in 302*"/clients") ok "тёмная выбрана → обратно на /clients";; *) bad "смена темы: $loc";; esac
[ "$(qsql "SELECT theme FROM users WHERE username='$USER_LOGIN'")" = "dark" ] && ok "выбор сохранён в users.theme" || bad "users.theme не dark"
case "$(html_theme /dashboard)" in *'data-theme="dark"'*) ok "страницы программы — тёмные";; *) bad "нет data-theme=dark на главной";; esac
for p in /sales/1/receipt "/barcodes/print?p%5B1%5D=1"; do
  case "$(html_theme "$p")" in *data-theme*) bad "печатная $p стала тёмной";; *) ok "печатная $p — светлая";; esac
done
case "$(curl -s "$BASE/login" | grep -o '<html[^>]*>' | head -1)" in *data-theme*) bad "вход не светлый";; *) ok "страница входа — светлая";; esac
TOKEN="$(csrf /dashboard)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" \
  --data-urlencode "theme=auto" --data-urlencode "redirect=//evil.example/x" "$BASE/settings/theme")
[ "$(qsql "SELECT theme FROM users WHERE username='$USER_LOGIN'")" = "light" ] && ok "непонятное значение темы → светлая" || bad "theme=auto не стало light"
case "$loc" in */dashboard) ok "чужой адрес возврата не принят → /dashboard";; *) bad "открытый редирект: $loc";; esac
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/dev/ui")
[ "$code" != "200" ] && ok "/dev/ui без входа не открывается ($code)" || bad "/dev/ui открыт без входа"
page="$(curl -s -b "$JAR" "$BASE/dev/ui")"
grep -q 'theme-light' <<<"$page" && grep -q 'theme-dark' <<<"$page" && grep -q 'data-ui-step' <<<"$page" && grep -q 'ui-drawer' <<<"$page" \
  && ok "/dev/ui (APP_DEBUG): обе темы, степпер, панель справа" || bad "/dev/ui: нет образца компонентов"
code=$(docker compose exec -T -e APP_DEBUG=0 app php -r 'require "app/autoload.php"; echo App\Core\Config::debug() ? "on" : "off";')
[ "$code" = "off" ] && ok "APP_DEBUG=0 выключает режим разработки" || bad "APP_DEBUG=0: $code"

echo "== «Продать» (этап 7.4)"
page="$(curl -s -b "$JAR" "$BASE/sales/create")"
grep -q 'data-pay="cash"' <<<"$page" && grep -q 'data-pay="card"' <<<"$page" && grep -q 'data-pay="credit"' <<<"$page" \
  && ok "три кнопки оплаты: Наличные / Карта / Рассрочка" || bad "нет кнопок оплаты на «Продать»"
grep -q 'id="clientModal"' <<<"$page" && grep -q 'id="newClientBtn"' <<<"$page" \
  && ok "окно выбора клиента с «Новый клиент» (владелец)" || bad "нет окна выбора/создания клиента"
grep -q 'name="client_id" id="clientIdInput">' <<<"$page" && ok "продажа открывается без клиента (client_id пустой)" || bad "client_id не пустой по умолчанию"
CAT="$(grep -o 'data-cat="[0-9][0-9]*"' <<<"$page" | head -1 | grep -o '[0-9][0-9]*')"
if [ -n "$CAT" ]; then
  got="$(curl -s -b "$JAR" "$BASE/products/search?q=&cat=$CAT" | grep -o '"id":[0-9]*' | wc -l | tr -d ' ')"
  want="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT LEAST(COUNT(*),24) FROM products WHERE category_id=$CAT AND is_active=1 AND location='shop' AND branch_id=1" 2>/dev/null | tr -d '\r')"
  [ "$got" = "$want" ] && [ "$got" != "0" ] && ok "быстрая категория №$CAT: $got товаров" || bad "категория №$CAT: в поиске $got, в базе $want"
else bad "на «Продать» нет быстрых категорий"; fi
# Рассрочка без клиента отклоняется сервером, чек не создаётся.
before="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM sales" 2>/dev/null | tr -d '\r')"
T="$(csrf /sales/create)"
body="$(curl -s -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "client_id=" --data-urlencode "months=3" --data-urlencode "down_payment=0" \
  --data-urlencode "cart_json=[{\"product_id\":1,\"quantity\":1,\"payment_method\":\"installment\"}]" "$BASE/sales")"
after="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM sales" 2>/dev/null | tr -d '\r')"
grep -q 'обязательно нужно выбрать клиента' <<<"$body" && [ "$before" = "$after" ] \
  && ok "рассрочка без клиента — отказ сервера, чека нет" || bad "рассрочка без клиента: чеков было $before, стало $after"
# Новый клиент из окна продажи: создаётся, тот же телефон — 409 с этим клиентом, без имени — 422.
QPHONE="+998 00 000 74 74"
T="$(csrf /sales/create)"
r="$(curl -s -w ' %{http_code}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "full_name=Smoke Quick 74" --data-urlencode "phone1=$QPHONE" "$BASE/clients/quick")"
QC_ID="$(grep -o '"client":{"id":[0-9]*' <<<"$r" | grep -o '[0-9]*$')"
[ -n "$QC_ID" ] && [ "${r##* }" = "200" ] && grep -q '"grade"' <<<"$r" && ok "POST /clients/quick: клиент №$QC_ID создан, с надёжностью и лимитом" || bad "POST /clients/quick: $r"
r="$(curl -s -w ' %{http_code}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "full_name=Другой" --data-urlencode "phone1=$QPHONE" "$BASE/clients/quick")"
[ "${r##* }" = "409" ] && grep -q "\"existing\":{\"id\":${QC_ID:-x}," <<<"$r" && ok "тот же телефон — 409 и этот же клиент" || bad "повтор телефона: $r"
r="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "full_name=" --data-urlencode "phone1=1" "$BASE/clients/quick")"
[ "$r" = "422" ] && ok "без имени — 422" || bad "без имени: $r"
r="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "full_name=X" --data-urlencode "phone1=1" "$BASE/clients/quick")"
[ "$r" = "419" ] && ok "без CSRF — 419" || bad "без CSRF: $r"
if [ -n "$QC_ID" ]; then
  docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "DELETE FROM activity_log WHERE entity_type='client' AND entity_id=$QC_ID; DELETE FROM clients WHERE id=$QC_ID" 2>/dev/null
  left="$(docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -N -e "SELECT COUNT(*) FROM clients WHERE id=$QC_ID OR phone1='$QPHONE'" 2>/dev/null | tr -d '\r')"
  [ "$left" = "0" ] && ok "тестовый клиент убран" || bad "тестовый клиент остался"
fi

echo "== «Клиенты и долги» (7.5): вкладки, фильтры, сверка сумм, «Сменить фото»"
show_amounts "$JAR"
page="$(curl -s -b "$JAR" "$BASE/clients")"
n="$(grep -o '<tr data-client=' <<<"$page" | wc -l | tr -d ' ')"
want="$(qsql0 "SELECT COUNT(*) FROM clients WHERE branch_id=1")"
[ "$n" = "$want" ] && grep -q 'id="clientPanel"' <<<"$page" && grep -q 'id="clients-data"' <<<"$page" \
  && ok "«Все клиенты»: $n строк (по одной на клиента), панель справа" || bad "«Все клиенты»: строк $n, в базе $want"
page="$(curl -s -b "$JAR" "$BASE/clients/debts")"
grep -q 'data-tab="debtors" aria-current="page"' <<<"$page" && ok "/clients/debts открывает «Должников»" || bad "/clients/debts не на «Должниках»"
# Сверка с прежними «Долгами»: итог «Долг» и «Просрочено» на экране = сумма по планам прежним запросом.
shown="$(grep -o 'data-sum="debt">[^<]*' <<<"$page" | sed 's/.*>//; s/[^0-9]//g')"
want="$(qsql0 "SELECT ROUND(SUM(GREATEST(ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0), 0))) FROM installment_plans ip JOIN sales s ON s.id = ip.sale_id WHERE s.branch_id = 1 AND ip.status IN ('active','overdue')")"
[ -n "$shown" ] && [ "$shown" = "$want" ] && ok "долг на экране $shown = прежним «Долгам» (SQL $want)" || bad "долг на экране «$shown», SQL $want"
shown="$(grep -o 'data-sum="overdue">[^<]*' <<<"$page" | sed 's/.*>//; s/[^0-9]//g')"
want="$(qsql0 "SELECT ROUND(SUM(sch.amount_due - sch.amount_paid)) FROM installment_schedule sch JOIN installment_plans ip ON ip.id = sch.plan_id JOIN sales s ON s.id = ip.sale_id WHERE s.branch_id = 1 AND ip.status IN ('active','overdue') AND sch.due_date < CURDATE() AND sch.amount_paid + 0.005 < sch.amount_due")"
[ -n "$shown" ] && [ "$shown" = "$want" ] && ok "просрочено на экране $shown = SQL $want" || bad "просрочено на экране «$shown», SQL $want"
page="$(curl -s -b "$JAR" "$BASE/clients?tab=overdue")"
n="$(grep -o '<tr data-client=' <<<"$page" | wc -l | tr -d ' ')"
want="$(qsql0 "SELECT COUNT(DISTINCT ip.client_id) FROM installment_schedule sch JOIN installment_plans ip ON ip.id = sch.plan_id JOIN sales s ON s.id = ip.sale_id WHERE s.branch_id = 1 AND ip.status IN ('active','overdue') AND sch.due_date < CURDATE() AND sch.amount_paid + 0.005 < sch.amount_due")"
[ "$n" = "$want" ] && [ "$(grep -o 'data-pay-plans=' <<<"$page" | wc -l | tr -d ' ')" = "$n" ] \
  && ok "«Просрочили»: $n клиентов, у каждого «Принять»" || bad "«Просрочили»: строк $n, в базе $want"
for qs in "tab=today" "tab=week" "grade=D" "grade=A&tab=debtors" "debt=big" "debt=small&sort=name" "sort=late&tab=overdue" "q=a" "tab=nope&grade=Z&debt=x&sort=y"; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/clients?$qs")
  [ "$code" = "200" ] && ok "/clients?$qs → 200" || bad "/clients?$qs → $code"
done
# «Сменить фото»: файл → POST /clients/{id}/photo (без CSRF — 419), фото сохраняется вне public/ и отдаётся по входу.
PPHONE="+998 00 000 75 75"
T="$(csrf /clients)"
r="$(curl -s -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "full_name=Smoke Photo 75" --data-urlencode "phone1=$PPHONE" "$BASE/clients/quick")"
PC_ID="$(grep -o '"client":{"id":[0-9]*' <<<"$r" | grep -o '[0-9]*$')"
IMG="smoke_photo_$$.jpg"   # в папке проекта: curl для Windows не видит /tmp из Git Bash
docker compose exec -T app php -r '$i = imagecreatetruecolor(400, 300); imagefill($i, 0, 0, imagecolorallocate($i, 200, 90, 120)); imagejpeg($i);' > "$IMG"
if [ -n "$PC_ID" ]; then
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -F "photo=@$IMG;type=image/jpeg" "$BASE/clients/$PC_ID/photo")
  [ "$code" = "419" ] && ok "фото без CSRF — 419" || bad "фото без CSRF: $code"
  T="$(csrf "/clients/$PC_ID")"
  grep -q 'data-photo-open' <<<"$(curl -s -b "$JAR" "$BASE/clients/$PC_ID")" && ok "в карточке есть «Сменить фото»" || bad "в карточке нет «Сменить фото»"
  loc=$(MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "redirect=/clients?c=$PC_ID" \
    -F "photo=@$IMG;type=image/jpeg" "$BASE/clients/$PC_ID/photo")
  PHOTO="$(qsql0 "SELECT photo FROM clients WHERE id=$PC_ID")"
  case "$loc" in *"/clients?c=$PC_ID") ;; *) bad "после фото: $loc";; esac
  if [ -n "$PHOTO" ] && [ "$PHOTO" != "NULL" ]; then
    ctype=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' -b "$JAR" "$BASE$PHOTO")
    [ -f "storage/uploads/clients/$(basename "$PHOTO")" ] && [ "${ctype%% *}" = "200" ] \
      && ok "фото сохранено ($PHOTO, $ctype), вернулись на /clients?c=$PC_ID" || bad "фото: $ctype"
    code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE$PHOTO")
    [ "$code" = "403" ] && ok "фото без входа — 403" || bad "фото без входа: $code"
    OLD="$PHOTO"
    T="$(csrf "/clients/$PC_ID")"
    curl -s -o /dev/null -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "photo=@$IMG;type=image/jpeg" "$BASE/clients/$PC_ID/photo"
    PHOTO="$(qsql0 "SELECT photo FROM clients WHERE id=$PC_ID")"
    [ "$PHOTO" != "$OLD" ] && [ ! -e "storage/uploads/clients/$(basename "$OLD")" ] && ok "замена фото: старый файл удалён" || bad "замена фото: старый файл остался"
    rm -f "storage/uploads/clients/$(basename "$PHOTO")"
  else bad "фото не сохранено (photo=$PHOTO)"; fi
  docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "DELETE FROM activity_log WHERE entity_type='client' AND entity_id=$PC_ID; DELETE FROM clients WHERE id=$PC_ID" 2>/dev/null
  [ "$(qsql0 "SELECT COUNT(*) FROM clients WHERE id=$PC_ID OR phone1='$PPHONE'")" = "0" ] && ok "тестовый клиент с фото убран" || bad "тестовый клиент с фото остался"
else bad "не создан клиент для проверки фото: $r"; fi
rm -f "$IMG"

echo "== Этап 7.6: товары, категории, приход, сжатие фото"
SM_LOG0="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM activity_log")"
P_AI0="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM products")"
C_AI0="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM categories")"
R_AI0="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM stock_receipts")"
STOCK0="$(qsql0 "SELECT GROUP_CONCAT(id, ':', qty_in_stock, ':', purchase_price ORDER BY id) FROM products")"
BIG="smoke_big_$$.jpg"   # в папке проекта: curl для Windows не видит /tmp из Git Bash
docker compose exec -T app php tests/make_test_photo.php > "$BIG"
bsize=$(wc -c < "$BIG" | tr -d ' ')
[ "$bsize" -gt 1000000 ] && ok "тестовый снимок 4000×3000 с EXIF ($bsize байт)" || bad "тестовый снимок: $bsize байт"
page="$(curl -s -b "$JAR" "$BASE/products?new=1")"
grep -q 'id="productDrawer"[^>]*data-open-now' <<<"$page" && grep -q 'name="size_qty\[\]"' <<<"$page" && grep -q 'name="barcode_mode"' <<<"$page" \
  && grep -q 'name="purchase_price"' <<<"$page" && ok "/products?new=1: панель «Новый товар» открыта — размеры, штрихкод, закупка" || bad "нет панели «Новый товар»"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -F "model=Smoke 7.6" -F "sale_price=1000" "$BASE/products")
[ "$code" = "419" ] && ok "новый товар без CSRF — 419" || bad "новый товар без CSRF: $code"
T="$(csrf /products)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "model=Smoke 7.6 dress" -F "sale_price=350 000" -F "purchase_price=220 000" \
  -F "size_name[]=S" -F "size_qty[]=2" -F "size_name[]=M" -F "size_qty[]=3" -F "size_name[]=L" -F "size_qty[]=0" -F "qty_in_stock=99" \
  -F "barcode_mode=auto" -F "photo=@$BIG;type=image/jpeg" "$BASE/products")
SP1="$(qsql0 "SELECT id FROM products WHERE model='Smoke 7.6 dress' ORDER BY id DESC LIMIT 1")"
row="$(qsql0 "SELECT CONCAT_WS('|', qty_in_stock, sizes, purchase_price, sale_price, barcode) FROM products WHERE id='${SP1:-0}'")"
CODE1="$(docker compose exec -T app php -r 'require "app/autoload.php"; echo App\Core\Barcode::generateForProduct((int) $argv[1]);' "${SP1:-0}" 2>/dev/null)"
[ -n "$SP1" ] && [ "$row" = "5|S, M|220000.00|350000.00|$CODE1" ] \
  && case "$loc" in *"/products") true;; *) false;; esac \
  && ok "товар с размерами S·2, M·3 — один товар: остаток 5, размеры «S, M», свой код ($row)" || bad "товар с размерами: $row, переход $loc"
SPHOTO="$(qsql0 "SELECT photo FROM products WHERE id='${SP1:-0}'")"
chk="$(docker compose exec -T app php -r '
require "app/autoload.php";
$f = "public/" . $argv[1]; $i = @getimagesize($f); $b = (string) @file_get_contents($f);
$t = App\Core\Upload::thumbPath($f); $j = @getimagesize($t);
echo max($i[0] ?? 0, $i[1] ?? 0), "|", strlen($b), "|", max($j[0] ?? 0, $j[1] ?? 0), "|", $b === "" || App\Core\Upload::hasMetadata($b, $i[2] ?? 0) || str_contains($b, "QARZ-GPS") ? "exif" : "clean";' "${SPHOTO#/}" 2>/dev/null)"   # без «/» в начале: Git Bash иначе делает из него путь Windows
side="${chk%%|*}"; rest="${chk#*|}"; psize="${rest%%|*}"; rest="${rest#*|}"; tside="${rest%%|*}"; meta="${rest#*|}"
[ "$side" = "1600" ] && [ "${psize:-999999}" -le 409600 ] && ok "фото 4000×3000 сохранено: длинная сторона $side px, $psize байт (≤ 400 КБ)" || bad "фото товара: $chk"
[ "$tside" = "320" ] && ok "маленькая копия 320 px для списков" || bad "копия 320: $chk"
[ "$meta" = "clean" ] && ok "в сохранённом фото нет EXIF и «координат»" || bad "в фото остались метаданные: $chk"
grep -q "$(basename "${SPHOTO%.*}")_t\." <<<"$(curl -s -b "$JAR" "$BASE/products?q=Smoke+7.6")" && ok "список товаров берёт маленькую копию" || bad "в списке не маленькая копия"
# Имена латиницей: кириллица в аргументах curl/docker из Git Bash на Windows приходит испорченной.
# Код с бирки: свой (сканером), занятый и «200…» — отказ.
TAG="SMK76-$$"
T="$(csrf /products)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "model=Smoke 7.6 tag" -F "sale_price=120000" -F "qty_in_stock=4" -F "barcode_mode=tag" -F "barcode=$TAG" "$BASE/products"
SP2="$(qsql0 "SELECT id FROM products WHERE barcode='$TAG'")"
[ -n "$SP2" ] && [ "$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP2")" = "4" ] && ok "код с бирки сохранён как есть ($TAG), остаток 4" || bad "код с бирки не сохранён"
for bc in "$TAG" "2000000000017" "a b"; do
  T="$(csrf /products)"
  curl -s -o /dev/null -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "model=Smoke 7.6 dup" -F "sale_price=1000" -F "barcode_mode=tag" -F "barcode=$bc" "$BASE/products"
  [ "$(qsql0 "SELECT COUNT(*) FROM products WHERE model='Smoke 7.6 dup'")" = "0" ] \
    && grep -q 'alert-danger' <<<"$(curl -s -b "$JAR" -c "$JAR" "$BASE/products?new=1")" && ok "код «$bc» отклонён, панель открыта с ошибкой" || bad "код «$bc» принят"
done
# Категории: окно (цвет, фото, «быстрая»), «+ новая» из панели (JSON), удалить только пустую.
T="$(csrf /products/categories)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "name=Smoke 7.6 category" -F "color=bad" -F "look=photo" -F "icon=gem" -F "quick=1" -F "photo=@$BIG;type=image/jpeg" "$BASE/categories"
SC1="$(qsql0 "SELECT id FROM categories WHERE name='Smoke 7.6 category'")"
crow="$(qsql0 "SELECT CONCAT_WS('|', color, icon, quick, photo) FROM categories WHERE id='${SC1:-0}'")"
CPHOTO="${crow##*|}"
cside="$(docker compose exec -T app php -r '$i = @getimagesize("public/" . $argv[1]); echo max($i[0] ?? 0, $i[1] ?? 0);' "${CPHOTO#/}" 2>/dev/null)"
[ -n "$SC1" ] && case "$crow" in "bad|gem|1|/uploads/categories/"*) true;; *) false;; esac && [ "$cside" = "1000" ] \
  && ok "категория с фото: цвет, значок, «в Продать», фото 1000 px ($crow)" || bad "категория с фото: $crow, сторона $cside"
r="$(curl -s -b "$JAR" -H 'Accept: application/json' --data-urlencode "_csrf=$(csrf /products)" --data-urlencode "name=Smoke 7.6 quick" "$BASE/categories/quick")"
SC2="$(grep -o '"id":[0-9]*' <<<"$r" | head -1 | grep -o '[0-9]*')"
[ -n "$SC2" ] && [ "$(qsql0 "SELECT name FROM categories WHERE id=$SC2")" = "Smoke 7.6 quick" ] && ok "«+ новая категория» из панели — JSON ($r)" || bad "/categories/quick: $r"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "_csrf=$(csrf /products)" --data-urlencode "name=Smoke 7.6 quick" "$BASE/categories/quick")
[ "$code" = "409" ] && ok "та же категория ещё раз — 409 (выбирается она же)" || bad "повтор категории: $code"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "name=Smoke x" "$BASE/categories/quick")
[ "$code" = "419" ] && ok "/categories/quick без CSRF — 419" || bad "/categories/quick без CSRF: $code"
docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "UPDATE products SET category_id=$SC1 WHERE id=$SP1" 2>/dev/null
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$(csrf /products/categories)" "$BASE/categories/$SC1/delete"
[ "$(qsql0 "SELECT COUNT(*) FROM categories WHERE id=$SC1")" = "1" ] && ok "категорию с товаром удалить нельзя" || bad "удалилась непустая категория"
page="$(curl -s -b "$JAR" "$BASE/products/categories")"
grep -q "data-cat-id=\"$SC1\"" <<<"$page" && grep -q 'id="catModal"' <<<"$page" && ok "«Категории»: плитки и окно категории" || bad "нет плиток категорий"
grep -q "Smoke 7.6 category" <<<"$(curl -s -b "$JAR" "$BASE/products?cat=$SC1")" || grep -q "Smoke 7.6 dress" <<<"$(curl -s -b "$JAR" "$BASE/products?cat=$SC1")" \
  && ok "«Открыть →» категории — список с её товарами" || bad "фильтр по категории"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$(csrf /products/categories)" "$BASE/categories/$SC2/delete"
[ "$(qsql0 "SELECT COUNT(*) FROM categories WHERE id=$SC2")" = "0" ] && ok "пустая категория удаляется" || bad "пустая категория не удалилась"
grep -q "data-cat=\"$SC1\"" <<<"$(curl -s -b "$JAR" "$BASE/sales/create")" && ok "категория «в Продать» с товаром — быстрая кнопка на «Продать»" || bad "нет быстрой кнопки категории"
docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "UPDATE categories SET quick=0 WHERE id=$SC1" 2>/dev/null
grep -q "data-cat=\"$SC1\"" <<<"$(curl -s -b "$JAR" "$BASE/sales/create")" && bad "категория без галочки — всё равно кнопка" || ok "без галочки «в Продать» — кнопки нет"
# Приход: два товара, «было / пришло / станет», закупка за штуку, поставщик; остатки сходятся с журналом.
page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/products/receive?add=$SP1")"
ONCE="$(grep -o 'name="_once" value="[^"]*"' <<<"$page" | sed 's/.*value="//;s/"$//')"
T="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
grep -q "\"id\":$SP1," <<<"$page" && grep -q 'data-cost-col' <<<"$page" && ok "/products/receive?add=ID: товар уже в приходе, колонка закупки у владельца" || bad "экран прихода без товара"
srch="$(curl -s -b "$JAR" "$BASE/products/receive/search?q=$TAG")"
grep -q "\"id\":$SP2," <<<"$srch" && grep -q '"cost":' <<<"$srch" && ok "поиск для прихода по коду с бирки, закупка видна владельцу" || bad "поиск прихода: $srch"
Q1="$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP1")"; Q2="$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP2")"
# У товара 7.6 есть размеры (этап 7.17): приход идёт строкой на размер, общий остаток считается так же.
V1S="$(qsql0 "SELECT id FROM product_variants WHERE product_id=${SP1:-0} AND name='S'")"
rcv() {
  curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "_once=$ONCE" \
    --data-urlencode "items[0][id]=$SP1" --data-urlencode "items[0][variant_id]=$V1S" --data-urlencode "items[0][qty]=3" --data-urlencode "items[0][cost]=210 000" \
    --data-urlencode "items[1][id]=$SP2" --data-urlencode "items[1][qty]=4" --data-urlencode "items[1][cost]=" \
    --data-urlencode "items[2][id]=$SP1" --data-urlencode "items[2][variant_id]=$V1S" --data-urlencode "items[2][qty]=1" --data-urlencode "supplier=Smoke supplier" "$BASE/products/receive"
}
res="$(rcv)"
RC="$(qsql0 "SELECT MAX(id) FROM stock_receipts WHERE supplier='Smoke supplier'")"
[ "$res" = "302 $BASE/products/receive?done=$RC" ] && ok "приход проведён → итог на экране ($res)" || bad "приход: $res"
N1="$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP1")"; N2="$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP2")"
[ "$N1" = "$((Q1 + 4))" ] && [ "$N2" = "$((Q2 + 4))" ] && ok "остатки: $Q1 → $N1 (3 + 1 в одной строке), $Q2 → $N2" || bad "остатки после прихода: $Q1→$N1, $Q2→$N2"
jr="$(qsql0 "SELECT CONCAT_WS('|', r.total_qty, r.total_cost, GROUP_CONCAT(CONCAT(i.product_id, ':', i.qty_before, '+', i.qty, '@', i.unit_cost) ORDER BY i.product_id)) FROM stock_receipts r JOIN stock_receipt_items i ON i.receipt_id = r.id WHERE r.id=$RC GROUP BY r.id")"
[ "$jr" = "8|840000.00|$SP1:$Q1+4@210000.00,$SP2:$Q2+4@0.00" ] && ok "журнал прихода: было → пришло, закупка за шт., итог ($jr)" || bad "журнал прихода: $jr"
[ "$(qsql0 "SELECT purchase_price FROM products WHERE id=$SP1")" = "210000.00" ] && ok "новая закупка записана в товар" || bad "закупка не обновилась"
sumok="$(qsql0 "SELECT COUNT(*) FROM products p WHERE p.id IN ($SP1,$SP2) AND p.qty_in_stock <> (SELECT i.qty_before + i.qty FROM stock_receipt_items i WHERE i.receipt_id=$RC AND i.product_id=p.id)")"
[ "$sumok" = "0" ] && ok "остатки после прихода сходятся с журналом (было + пришло = стало)" || bad "остатки не сходятся с журналом"
res="$(rcv)"
[ "$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP1")" = "$N1" ] && [ "$(qsql0 "SELECT COUNT(*) FROM stock_receipts WHERE supplier='Smoke supplier'")" = "1" ] \
  && ok "повтор той же формы (двойной клик) прихода не повторяет ($res)" || bad "приход провёлся дважды"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "items[0][id]=$SP1" --data-urlencode "items[0][qty]=5" "$BASE/products/receive")
[ "$code" = "419" ] && [ "$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP1")" = "$N1" ] && ok "приход без CSRF — 419, остаток прежний" || bad "приход без CSRF: $code"
page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/products/receive")"
T="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
ONCE="$(grep -o 'name="_once" value="[^"]*"' <<<"$page" | sed 's/.*value="//;s/"$//')"
res=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "_once=$ONCE" \
  --data-urlencode "items[0][id]=$SP1" --data-urlencode "items[0][variant_id]=$V1S" --data-urlencode "items[0][qty]=2" --data-urlencode "items[1][id]=999999" --data-urlencode "items[1][qty]=1" "$BASE/products/receive")
[ "$(qsql0 "SELECT qty_in_stock FROM products WHERE id=$SP1")" = "$N1" ] && [ "$(qsql0 "SELECT COUNT(*) FROM stock_receipts WHERE id > $RC")" = "0" ] \
  && ok "приход с чужим/несуществующим товаром не проводится целиком (откат)" || bad "приход с чужим товаром частично проведён"
grep -q "Smoke supplier" <<<"$page" && grep -q "/barcodes?receipt=$RC" <<<"$page" && ok "«Последние приходы»: поставщик и наклейки на приход" || bad "нет последних приходов"
[ "$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" "$BASE/products/receive/$RC/labels")" = "$BASE/barcodes?receipt=$RC" ] && ok "старый адрес наклеек прихода → «Штрихкоды»" || bad "старые наклейки прихода не ведут в «Штрихкоды»"
lbl="$(curl -s -b "$JAR" "$BASE/barcodes?receipt=$RC")"
grep -q "$TAG" <<<"$lbl" && grep -q "\"preset\":{[^}]*\"$SP2\":4" <<<"$lbl" && ok "наклейки на приход: товары прихода отмечены, по сколько пришло" || bad "наклейки на приход"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/products/receive/999999/labels")" = "404" ] && ok "наклейки чужого/нет прихода — 404" || bad "наклейки несуществующего прихода"
# Уборка: тестовые товары, категории, приход, файлы фото, журнал; счётчики номеров — как были.
for f in "$SPHOTO" "$CPHOTO"; do
  [ -n "$f" ] && [ "$f" != "NULL" ] && rm -f "public$f" "public$(sed -E 's/\.(jpg|jpeg|png|webp)$/_t.\1/' <<<"$f")"
done
docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "DELETE FROM stock_receipts WHERE id > $R_AI0; DELETE FROM products WHERE id > $P_AI0;
  DELETE FROM categories WHERE id > $C_AI0; DELETE FROM activity_log WHERE id > $SM_LOG0 AND entity_type IN ('product','category','stock_receipt');
  ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE categories AUTO_INCREMENT = 1; ALTER TABLE stock_receipts AUTO_INCREMENT = 1; ALTER TABLE stock_receipt_items AUTO_INCREMENT = 1" 2>/dev/null
rm -f "$BIG"
[ "$(qsql0 "SELECT GROUP_CONCAT(id, ':', qty_in_stock, ':', purchase_price ORDER BY id) FROM products")" = "$STOCK0" ] \
  && [ "$(qsql0 "SELECT COUNT(*) FROM categories WHERE id > $C_AI0")" = "0" ] && [ ! -e "public$SPHOTO" ] \
  && ok "тестовые товары, категории, приход и фото убраны; остатки демо как были" || bad "после 7.6 остались следы"

echo "== Этап 7.7: склад — два остатка и перемещение"
P77="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM products")"
MV77="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM stock_moves")"
R77="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM stock_receipts")"
LOG77="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM activity_log")"
ST77="$(qsql0 "SELECT GROUP_CONCAT(id, ':', qty_in_stock ORDER BY id) FROM products")"
WH77="$(qsql0 "SELECT COALESCE(GROUP_CONCAT(product_id, ':', qty ORDER BY product_id), '') FROM product_stock")"
bad_place="$(qsql0 "SELECT COUNT(*) FROM products p JOIN product_stock ws ON ws.product_id = p.id WHERE ws.qty < 0 OR ws.qty > p.qty_in_stock")"
[ "$bad_place" = "0" ] && ok "по местам: склад не больше общего и не отрицательный (магазин + склад = qty_in_stock)" || bad "по местам не сходится: $bad_place"
[ "$(qsql0 "SELECT COUNT(*) FROM products p WHERE p.location='warehouse' AND p.qty_in_stock > 0 AND NOT EXISTS (SELECT 1 FROM product_stock ws WHERE ws.product_id = p.id)")" = "0" ] \
  && ok "миграция 018: товары «дома» с остатком — на складе" || bad "товары «дома» без строки склада"
loc=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" "$BASE/products?loc=warehouse&q=a")
[ "$loc" = "302 $BASE/products/stock?q=a" ] && ok "старое /products?loc=warehouse → /products/stock ($loc)" || bad "старый адрес склада: $loc"
page="$(curl -s -b "$JAR" "$BASE/products/stock?show=all")"
grep -q 'id="stockForm"' <<<"$page" && grep -q 'name="to" value="shop"' <<<"$page" && grep -q 'data-stock-row' <<<"$page" \
  && ok "/products/stock: таблица с двумя остатками и панель «Переместить»" || bad "нет экрана склада"
# Тестовый товар: 5 шт. в магазине.
T="$(csrf /products)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "model=Smoke 7.7 stock" -F "sale_price=90000" -F "qty_in_stock=5" "$BASE/products"
SP7="$(qsql0 "SELECT id FROM products WHERE model='Smoke 7.7 stock' AND id > $P77 ORDER BY id DESC LIMIT 1")"
place() { qsql0 "SELECT CONCAT(p.qty_in_stock, '/', COALESCE(ws.qty, 0)) FROM products p LEFT JOIN product_stock ws ON ws.product_id = p.id AND ws.location = 'warehouse' WHERE p.id = $SP7"; }
[ -n "$SP7" ] && [ "$(place)" = "5/0" ] && ok "тестовый товар №$SP7: общий 5, склад 0" || bad "тестовый товар не создан: $SP7 $(place)"
mv() {   # $1 = shop|warehouse, $2 = сколько; ответ — код и адрес
  local pg t o
  pg="$(curl -s -b "$JAR" -c "$JAR" "$BASE/products/stock?show=all")"
  t="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$pg" | head -1 | sed 's/.*value="//;s/"$//')"
  o="$(grep -o 'name="_once" value="[^"]*"' <<<"$pg" | sed 's/.*value="//;s/"$//')"
  MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "_once=$o" \
    --data-urlencode "to=$1" --data-urlencode "items[$SP7][on]=1" --data-urlencode "items[$SP7][qty]=$2" --data-urlencode "redirect=/products/stock?show=all" "$BASE/products/stock/move"
}
res="$(mv warehouse 3)"; B1="$(qsql0 "SELECT MAX(batch_id) FROM stock_moves")"
[ "$(place)" = "5/3" ] && [ "$res" = "302 $BASE/products/stock?show=all&done=$B1" ] && ok "магазин → склад 3: общий 5, склад 3 ($res)" || bad "магазин → склад: $(place) $res"
srch="$(curl -s -b "$JAR" "$BASE/products/search?q=Smoke+7.7")"
grep -q "\"id\":$SP7,[^}]*\"qty_in_stock\":2,\"qty_wh\":3" <<<"$srch" && ok "поиск «Продать»: в магазине 2, на складе 3" || bad "поиск продажи: $srch"
mv shop 3 >/dev/null
[ "$(place)" = "5/0" ] && ok "склад → магазин 3: туда-обратно общий остаток не изменился (5)" || bad "туда-обратно: $(place)"
res="$(mv shop 2)"
[ "$(place)" = "5/0" ] && [ "$(qsql0 "SELECT COUNT(*) FROM stock_moves WHERE id > $MV77")" = "2" ] && ok "склад → магазин больше, чем на складе — отказ, ничего не изменилось" || bad "перемещение сверх остатка: $(place) $res"
res="$(mv warehouse 9)"
[ "$(place)" = "5/0" ] && ok "магазин → склад больше, чем в магазине — отказ" || bad "магазин → склад сверх: $(place)"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "to=warehouse" --data-urlencode "items[$SP7][on]=1" --data-urlencode "items[$SP7][qty]=1" "$BASE/products/stock/move")
[ "$code" = "419" ] && [ "$(place)" = "5/0" ] && ok "перемещение без CSRF — 419" || bad "перемещение без CSRF: $code"
mv warehouse 5 >/dev/null
[ "$(place)" = "5/5" ] && ok "весь товар на складе: магазин 0, склад 5" || bad "всё на склад: $(place)"
# Продажа товара, который есть только на складе, — отказ с подсказкой «перенесите в магазин».
show_amounts "$JAR"
TOKEN="$(csrf /sales/create)"
body="$(curl -s -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "months=3" --data-urlencode "down_payment=0" \
  --data-urlencode "cart_json=[{\"product_id\":$SP7,\"quantity\":1,\"unit_price\":\"90000\",\"payment_method\":\"cash\"}]" "$BASE/sales")"
grep -q 'перенесите в магазин' <<<"$body" && [ "$(place)" = "5/5" ] && [ "$(qsql0 "SELECT COUNT(*) FROM sale_items WHERE product_id=$SP7")" = "0" ] \
  && ok "продажа товара только со склада отклонена: «перенесите в магазин», остаток прежний" || bad "продажа со склада: $(place)"
# Приход «на склад».
page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/products/receive?add=$SP7")"
grep -q 'name="location" value="warehouse"' <<<"$page" && ok "приход: переключатель «в магазин / на склад»" || bad "нет переключателя места в приходе"
T="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
ONCE="$(grep -o 'name="_once" value="[^"]*"' <<<"$page" | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "_once=$ONCE" --data-urlencode "location=warehouse" \
  --data-urlencode "items[0][id]=$SP7" --data-urlencode "items[0][qty]=2" "$BASE/products/receive"
[ "$(place)" = "7/7" ] && [ "$(qsql0 "SELECT location FROM stock_receipts WHERE id > $R77 ORDER BY id DESC LIMIT 1")" = "warehouse" ] \
  && ok "приход на склад +2: общий 7, склад 7, в журнале прихода — «склад»" || bad "приход на склад: $(place)"
# Старая кнопка POST /products/{id}/move: всё со склада — в магазин.
code=$(MSYS2_ARG_CONV_EXCL="redirect=" curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$(csrf /products/stock)" \
  --data-urlencode "redirect=/products" "$BASE/products/$SP7/move")
[ "$(place)" = "7/0" ] && [ "$code" = "302 $BASE/products" ] && ok "старое POST /products/{id}/move: всё со склада в магазин ($code)" || bad "старое перемещение: $(place) $code"
B2="$(qsql0 "SELECT MAX(batch_id) FROM stock_moves")"
[ "$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" "$BASE/products/stock/$B2/labels")" = "$BASE/barcodes?move=$B2" ] && ok "старый адрес наклеек перемещения → «Штрихкоды»" || bad "наклейки перемещения не ведут в «Штрихкоды»"
lbl="$(curl -s -b "$JAR" "$BASE/barcodes?move=$B2")"
grep -q "\"preset\":{\"$SP7\":7}" <<<"$lbl" && ok "наклейки на перемещённое: 7 шт." || bad "наклейки на перемещение"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/products/stock/999999/labels")" = "404" ] && ok "наклейки несуществующего перемещения — 404" || bad "наклейки чужого перемещения"
jr="$(qsql0 "SELECT GROUP_CONCAT(CONCAT(from_loc, '>', to_loc, ':', qty) ORDER BY id) FROM stock_moves WHERE id > $MV77")"
[ "$jr" = "shop>warehouse:3,warehouse>shop:3,shop>warehouse:5,warehouse>shop:7" ] && ok "журнал перемещений: $jr" || bad "журнал перемещений: $jr"
grep -q 'Smoke 7.7 stock' <<<"$(curl -s -b "$JAR" "$BASE/products/stock?show=all")" && ok "«Последние перемещения» и строка товара на экране" || bad "товара нет на экране склада"
# Уборка: тестовый товар (строки склада и журнал уходят каскадом), приход, журнал действий; остатки демо как были.
docker compose exec -T db mariadb -uqarz -pqarz qarz_pro -e "DELETE FROM stock_moves WHERE id > $MV77; DELETE FROM stock_receipts WHERE id > $R77;
  DELETE FROM products WHERE id > $P77; DELETE FROM activity_log WHERE id > $LOG77 AND entity_type IN ('product','stock_receipt');
  ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE stock_moves AUTO_INCREMENT = 1; ALTER TABLE stock_receipts AUTO_INCREMENT = 1;
  ALTER TABLE stock_receipt_items AUTO_INCREMENT = 1" 2>/dev/null
[ "$(qsql0 "SELECT GROUP_CONCAT(id, ':', qty_in_stock ORDER BY id) FROM products")" = "$ST77" ] \
  && [ "$(qsql0 "SELECT COALESCE(GROUP_CONCAT(product_id, ':', qty ORDER BY product_id), '') FROM product_stock")" = "$WH77" ] \
  && ok "тестовый товар и перемещения убраны; остатки демо по местам как были" || bad "после 7.7 остались следы"

echo "== Этап 7.17: размеры товара — остаток у каждого"
show_amounts "$JAR"
P717="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM products")"
R717="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM stock_receipts")"
LOG717="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM activity_log")"
ST717="$(qsql0 "SELECT GROUP_CONCAT(id, ':', qty_in_stock ORDER BY id) FROM products")"
[ "$(qsql0 "SELECT COUNT(*) FROM product_variants")" = "0" ] && ok "миграция 021 на демо-базе: у нынешних товаров размеров нет" || bad "в демо-базе появились размеры у старых товаров"
[ "$(qsql0 "SELECT COUNT(*) FROM sale_items WHERE variant_id IS NOT NULL")" = "0" ] && ok "в прежних чеках размер не записан (как было)" || bad "в прежних чеках появился размер"
# Товар с размерами: S·2, M·3 → остаток товара 5, остаток у каждого размера свой.
T="$(csrf /products)"
curl -s -o /dev/null -b "$JAR" -c "$JAR" -F "_csrf=$T" -F "model=Smoke 717 sizes" -F "sale_price=120000" \
  -F "size_name[]=S" -F "size_qty[]=2" -F "size_name[]=M" -F "size_qty[]=3" "$BASE/products"
SP17="$(qsql0 "SELECT id FROM products WHERE model='Smoke 717 sizes' ORDER BY id DESC LIMIT 1")"
sizes17() { qsql0 "SELECT GROUP_CONCAT(name, ':', qty ORDER BY sort, id) FROM product_variants WHERE product_id=${SP17:-0}"; }
total17() { qsql0 "SELECT qty_in_stock FROM products WHERE id=${SP17:-0}"; }
[ -n "$SP17" ] && [ "$(sizes17)" = "S:2,M:3" ] && [ "$(total17)" = "5" ] \
  && ok "новый товар №$SP17 с размерами: S·2, M·3, остаток товара 5 = сумма размеров" || bad "товар с размерами: $SP17 $(sizes17) $(total17)"
VM17="$(qsql0 "SELECT id FROM product_variants WHERE product_id=${SP17:-0} AND name='M'")"
VMC17="$(qsql0 "SELECT barcode FROM product_variants WHERE id=${VM17:-0}")"
case "$VMC17" in 201*) ok "у размера свой штрихкод $VMC17";; *) bad "штрихкод размера: $VMC17";; esac
page="$(curl -s -b "$JAR" "$BASE/products?q=Smoke+717")"
grep -q 'gd-vsize' <<<"$page" && grep -q 'S <b>2</b>' <<<"$page" && grep -q 'M <b>3</b>' <<<"$page" \
  && ok "«Товары»: у размеров виден свой остаток" || bad "в списке товаров нет остатков по размерам"
srch="$(curl -s -b "$JAR" "$BASE/products/search?q=Smoke+717")"
grep -q "\"variants\":\[{\"id\":[0-9]*,\"name\":\"S\",\"qty\":2},{\"id\":$VM17,\"name\":\"M\",\"qty\":3}\]" <<<"$srch" \
  && ok "«Продать»: поиск отдаёт размеры с остатками" || bad "поиск продажи без размеров: $srch"
scan="$(curl -s -b "$JAR" "$BASE/products/search?q=$VMC17")"
grep -q "\"pick_variant\":$VM17" <<<"$scan" && ok "сканер нашёл размер по его штрихкоду" || bad "сканер не нашёл размер: $scan"
# Продажа размера M: меняется остаток именно этого размера.
TOKEN="$(csrf /sales/create)"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "months=3" --data-urlencode "down_payment=0" \
  --data-urlencode "cart_json=[{\"product_id\":$SP17,\"variant_id\":$VM17,\"quantity\":1,\"unit_price\":\"120000\",\"payment_method\":\"cash\"}]" "$BASE/sales")
S717="$(grep -o 'sales/[0-9]*' <<<"$loc" | grep -o '[0-9]*')"
[ -n "$S717" ] && [ "$(sizes17)" = "S:2,M:2" ] && [ "$(total17)" = "4" ] \
  && ok "продали M: M 3 → 2, S не тронут, остаток товара 4 = сумма размеров" || bad "продажа размера: $loc $(sizes17) $(total17)"
I717="$(qsql0 "SELECT id FROM sale_items WHERE sale_id=${S717:-0}")"
[ "$(qsql0 "SELECT variant_id FROM sale_items WHERE id=${I717:-0}")" = "$VM17" ] && ok "в строке чека записан проданный размер" || bad "размер в чеке не записан"
grep -q 'Smoke 717 sizes · M' <<<"$(curl -s -b "$JAR" "$BASE/sales/${S717:-0}/receipt")" && ok "на чеке виден размер" || bad "на чеке нет размера"
# Товар с размерами без размера продать нельзя.
TOKEN="$(csrf /sales/create)"
body="$(curl -s -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "months=3" --data-urlencode "down_payment=0" \
  --data-urlencode "cart_json=[{\"product_id\":$SP17,\"quantity\":1,\"unit_price\":\"120000\",\"payment_method\":\"cash\"}]" "$BASE/sales")"
grep -q 'выберите размер' <<<"$body" && [ "$(sizes17)" = "S:2,M:2" ] && ok "продажа без размера отклонена, остатки прежние" || bad "продажа без размера прошла: $(sizes17)"
TOKEN="$(csrf /sales/create)"
body="$(curl -s -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "months=3" --data-urlencode "down_payment=0" \
  --data-urlencode "cart_json=[{\"product_id\":$SP17,\"variant_id\":$VM17,\"quantity\":9,\"unit_price\":\"120000\",\"payment_method\":\"cash\"}]" "$BASE/sales")"
[ "$(sizes17)" = "S:2,M:2" ] && [ "$(total17)" = "4" ] && ok "продажа размера сверх остатка отклонена, остатки прежние" || bad "продажа сверх остатка размера: $(sizes17)"
# Возврат возвращает штуки в тот же размер.
TOKEN="$(csrf "/sales/${S717:-0}/return")"
loc=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "sale_item_id=${I717:-0}" \
  --data-urlencode "quantity=1" --data-urlencode "reason=smoke 717" "$BASE/sales/${S717:-0}/return")
[ "$(sizes17)" = "S:2,M:3" ] && [ "$(total17)" = "5" ] && ok "возврат вернул штуку в размер M: снова S·2, M·3, товар 5" || bad "возврат размера: $loc $(sizes17) $(total17)"
# Приход — строка на размер.
page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/products/receive?add=$SP17")"
grep -q "\"variants\":\[{\"id\":[0-9]*,\"name\":\"S\",\"qty\":2},{\"id\":$VM17,\"name\":\"M\",\"qty\":3}\]" <<<"$page" \
  && ok "«Приход»: у товара строка на каждый размер" || bad "в приходе нет размеров"
T="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
ONCE="$(grep -o 'name="_once" value="[^"]*"' <<<"$page" | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "_once=$ONCE" \
  --data-urlencode "items[0][id]=$SP17" --data-urlencode "items[0][variant_id]=$VM17" --data-urlencode "items[0][qty]=2" "$BASE/products/receive"
[ "$(sizes17)" = "S:2,M:5" ] && [ "$(total17)" = "7" ] \
  && [ "$(qsql0 "SELECT variant_id FROM stock_receipt_items WHERE receipt_id=(SELECT MAX(id) FROM stock_receipts)")" = "$VM17" ] \
  && ok "приход +2 на размер M: M 3 → 5, товар 7, в журнале прихода размер" || bad "приход на размер: $(sizes17) $(total17)"
# Приход товару с размерами без размера не проводится.
page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/products/receive?add=$SP17")"
T="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
ONCE="$(grep -o 'name="_once" value="[^"]*"' <<<"$page" | sed 's/.*value="//;s/"$//')"
R_BEFORE="$(qsql0 "SELECT COUNT(*) FROM stock_receipts")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "_once=$ONCE" \
  --data-urlencode "items[0][id]=$SP17" --data-urlencode "items[0][qty]=3" "$BASE/products/receive"
[ "$(sizes17)" = "S:2,M:5" ] && [ "$(total17)" = "7" ] && [ "$(qsql0 "SELECT COUNT(*) FROM stock_receipts")" = "$R_BEFORE" ] \
  && ok "приход товару с размерами без размера не проводится" || bad "приход без размера прошёл: $(sizes17) $(total17)"
# Правка товара: строка размеров собрана из самих размеров и руками не меняется.
page="$(curl -s -b "$JAR" "$BASE/products/$SP17/edit")"
grep -q 'gd-vsize' <<<"$page" && ! grep -q 'name="sizes"' <<<"$page" && ok "правка товара: размеры с остатком, поле «Размеры» не правится" || bad "в правке товара поле размеров осталось"
T="$(csrf "/products/$SP17/edit")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$T" --data-urlencode "model=Smoke 717 sizes" --data-urlencode "sale_price=120000" \
  --data-urlencode "sizes=XXL" --data-urlencode "is_active=1" "$BASE/products/$SP17"
[ "$(qsql0 "SELECT sizes FROM products WHERE id=$SP17")" = "S, M" ] && ok "подсунутая строка размеров не записывается" || bad "строку размеров переписали: $(qsql0 "SELECT sizes FROM products WHERE id=$SP17")"
# Уборка: продажа через общий сценарий (он возвращает штуки и в размер), потом тестовый товар и приход.
if [ -n "${S717:-}" ]; then
  out="$(docker compose exec -T app php tests/purge_test_traces.php --sales="$S717" --apply 2>&1)"
  grep -q 'Удалено' <<<"$out" && ok "тестовая продажа 7.17 удалена, база сходится" || bad "уборка продажи 7.17: $out"
fi
qsql0 "DELETE FROM stock_receipts WHERE id > $R717; DELETE FROM products WHERE id > $P717;
  DELETE FROM activity_log WHERE id > $LOG717 AND entity_type IN ('product','stock_receipt');
  ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE product_variants AUTO_INCREMENT = 1;
  ALTER TABLE stock_receipts AUTO_INCREMENT = 1; ALTER TABLE stock_receipt_items AUTO_INCREMENT = 1; ALTER TABLE activity_log AUTO_INCREMENT = 1"
[ "$(qsql0 "SELECT GROUP_CONCAT(id, ':', qty_in_stock ORDER BY id) FROM products")" = "$ST717" ] \
  && [ "$(qsql0 "SELECT COUNT(*) FROM product_variants")" = "0" ] \
  && ok "тестовый товар с размерами убран; остатки демо как были" || bad "после 7.17 остались следы"

echo "== Этап 7.9: касса, отчёты, настройки в новом стиле"
show_amounts "$JAR"
Y="$(date +%Y)"
page="$(curl -s -b "$JAR" "$BASE/reports/income?from=$Y-01-01&to=$(date +%F)")"
[ "$(grep -o 'class="ui-kpi' <<<"$page" | wc -l)" -ge 4 ] && grep -q 'class="rp-bars"' <<<"$page" && grep -q 'rp-split' <<<"$page" \
  && grep -q 'href="/reports/export.csv?from=' <<<"$page" && ok "«Деньги» за год: 4 цифры, столбики, «Как платили», Excel" || bad "«Деньги» за год не в новом виде"
for p in /reports/income /reports /reports/sales /reports/returns; do
  grep -q 'class="ui-seg rp-seg' <<<"$(curl -s -b "$JAR" "$BASE$p")" && ok "$p: период Сегодня / Неделя / Месяц / Год" || bad "$p: нет переключателя периода"
done
res=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR" "$BASE/reports?day=$Y-01-05")
[ "$res" = "302 $BASE/reports/income?day=$Y-01-05#cash-day" ] && ok "старый /reports?day= → «Деньги», касса за день" || bad "/reports?day= → $res"
RC="$(qsql0 "SELECT receipt_number FROM sales ORDER BY id LIMIT 1")"
grep -q ">$RC</b>" <<<"$(curl -s -b "$JAR" "$BASE/reports/sales?q=$RC")" && ok "«Чеки»: поиск по номеру $RC (по всем дням)" || bad "«Чеки»: не нашёл $RC"
grep -q 'class="cs-' <<<"$(curl -s -b "$JAR" "$BASE/cash")" && ok "«Касса» в новом виде" || bad "«Касса» в старом виде"
for tab in shop staff printer phone telegram backup privacy password system; do
  page="$(curl -s -b "$JAR" "$BASE/settings?tab=$tab")"
  [ "$(grep -o 'class="set-pane' <<<"$page" | wc -l)" = "1" ] && grep -q "data-tab=\"$tab\" aria-current=\"page\"" <<<"$page" \
    && ok "Настройки → $tab: один раздел, отмечен слева" || bad "Настройки → $tab не открылся"
done
grep -q 'action="/settings/password"' <<<"$(curl -s -b "$JAR" "$BASE/settings?tab=profile")" && ok "старое ?tab=profile → «Мой пароль»" || bad "?tab=profile не открыл пароль"
code="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -g "$BASE/settings?tab[]=x")"
[ "$code" = "200" ] && ok "?tab[]=… не ломает страницу" || bad "?tab[]= → $code"
# После аудита, совет 3: номер версии в «О программе». В Docker файла version.txt нет — ждём «не из установщика».
page="$(curl -s -b "$JAR" "$BASE/settings?tab=system")"
grep -q '<strong data-app-version>не из установщика</strong>' <<<"$page" \
  && ok "«О программе»: версия без version.txt — «не из установщика»" || bad "в «О программе» нет строки с версией"
printf '9.9.9\n' > version.txt
page="$(curl -s -b "$JAR" "$BASE/settings?tab=system")"
rm -f version.txt
grep -q '<strong data-app-version>9.9.9</strong>' <<<"$page" \
  && ok "«О программе»: version.txt от сборки — показан его номер" || bad "version.txt есть, а номер в настройках не появился"
# После аудита, совет 5: «Собрать отчёт для поддержки» — только владелец, только POST с токеном.
grep -q 'action="/settings/support-report"' <<<"$page" && grep -q 'data-support-report' <<<"$page" \
  && ok "«О программе»: кнопка «Собрать отчёт для поддержки»" || bad "нет кнопки отчёта для поддержки"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/settings/support-report")" = "404" ] \
  && ok "отчёт для поддержки: ссылкой (GET) не скачать" || bad "GET /settings/support-report отвечает не 404"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "_csrf=нет" "$BASE/settings/support-report")" = "419" ] \
  && ok "отчёт для поддержки: без CSRF-токена 419" || bad "отчёт для поддержки отдаётся без токена"
t="$(csrf /settings)"
RZIP="$(mktemp)"
RHDR="$(curl -s -D - -o "$RZIP" -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" "$BASE/settings/support-report")"
grep -qi 'Content-Type: application/zip' <<<"$RHDR" && grep -qi 'filename="shopbase-support-' <<<"$RHDR" \
  && ok "отчёт для поддержки: отдаётся zip с именем shopbase-support-…" || bad "заголовки отчёта: $(grep -i 'content-\|filename' <<<"$RHDR" | tr '\r\n' ' ')"
head -c 4 "$RZIP" | grep -q 'PK' && [ "$(stat -c%s "$RZIP")" -gt 500 ] \
  && ok "отчёт для поддержки: внутри настоящий архив ($(stat -c%s "$RZIP") байт)" || bad "отчёт не похож на zip: $(stat -c%s "$RZIP") байт"
python -I -c "
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1])
bad = z.testzip()
names = z.namelist()
txt = z.read('otchet.txt').decode('utf-8')
assert bad is None, bad
assert names == ['otchet.txt', 'app.log'], names
assert 'password_hash' not in txt and '\$2y\$' not in txt, 'в отчёте хеши паролей'
assert 'не из установщика' in txt, 'в отчёте нет версии'
print('ok')
" "$RZIP" >/dev/null 2>&1 \
  && ok "отчёт для поддержки: otchet.txt и app.log, без хешей паролей" || bad "содержимое отчёта не прошло проверку"
grep -q 'Собран отчёт для поддержки' <<<"$(curl -s -b "$JAR" "$BASE/settings/activity")" \
  && ok "журнал показывает «Собран отчёт для поддержки»" || bad "сбор отчёта не попал в журнал действий"
rm -f "$RZIP"
CJAR="$(mktemp)"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login"
page="$(curl -s -b "$CJAR" "$BASE/settings")"
tabs="$(grep -o 'data-tab="[a-z]*"' <<<"$page" | tr '\n' ' ')"
[ "$tabs" = 'data-tab="printer" data-tab="telegram" data-tab="password" ' ] && ok "кассиру видны 3 раздела настроек (без магазина, сотрудников, копий, системы)" || bad "разделы кассира: $tabs"
page="$(curl -s -b "$CJAR" "$BASE/settings?tab=system")"
grep -q 'data-tab="system"\|healthDataSize\|settings/activity' <<<"$page" && bad "кассир открыл «О программе»" || ok "кассир: ?tab=system → свой раздел, системы нет"
grep -q 'data-support-report' <<<"$page" && bad "кассир видит кнопку отчёта для поддержки" || ok "кассиру не видна кнопка отчёта для поддержки"
[ "$(cash_code POST /settings/support-report)" = "403" ] && ok "кассир POST /settings/support-report → 403" || bad "кассир скачал отчёт для поддержки"
grep -q 'export.csv' <<<"$(curl -s -b "$CJAR" "$BASE/reports/sales")" && bad "кассиру видна кнопка Excel" || ok "кассиру нет кнопки Excel (нет reports.view)"
rm -f "$CJAR"

echo "== Этап 7.11: «Штрихкоды» — массовая печать наклеек"
# Цикл прав выше сохранял настройки наклейки (POST /barcodes/settings) — начинаем с настроек по умолчанию.
qsql0 "DELETE FROM app_settings WHERE setting_key IN ('label_size','label_fields')"
LOG711="$(qsql0 "SELECT COALESCE(MAX(id), 0) FROM activity_log")"
P711="$(qsql0 "SELECT COALESCE(MAX(id), 0) FROM products")"
lbl="$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[1]=2&p[4]=2&p[5]=2")"
[ "$(grep -o 'class="lbl"' <<<"$lbl" | wc -l)" = "6" ] && ok "печать 3 товаров × 2 наклейки — 6 наклеек" || bad "печать 3×2: $(grep -o 'class="lbl"' <<<"$lbl" | wc -l) наклеек"
c1="$(qsql0 "SELECT barcode FROM products WHERE id=1")"
[ "$(grep -o "data-code=\"$c1\"" <<<"$lbl" | wc -l)" = "2" ] && ok "у наклейки код товара (data-code)" || bad "нет кода товара на наклейке"
grep -q '@page { size: 50mm 30mm; margin: 0; }' <<<"$lbl" && grep -q -- '--l-bars\|--l-name:5.4mm' <<<"$lbl" && ok "по умолчанию 50 × 30: @page по размеру наклейки, название 5,4 мм" || bad "нет @page 50×30"
grep -q 'id="lblSheet"[^>]*data-auto-print' <<<"$lbl" && bad "без go=1 печать сама не должна открываться" || ok "без go=1 окно печати не открывается само"
grep -q 'data-auto-print' <<<"$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[1]=1&go=1")" && ok "go=1 (кнопка «Печать» экрана) — окно печати само" || bad "go=1 не включает печать"
lbl="$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[1]=1&size=58x40&f[]=name&f[]=price")"
grep -q '@page { size: 58mm 40mm; margin: 0; }' <<<"$lbl" && grep -q 'class="lbl-sheet f-name f-price"' <<<"$lbl" && grep -q -- '--l-head:0mm' <<<"$lbl" \
  && ok "58 × 40 без логотипа: своя @page, шапка 0 мм" || bad "58×40 / поля не применились"
lbl="$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[1]=1&size=99x99&f[]=evil")"
grep -q '@page { size: 50mm 30mm' <<<"$lbl" && grep -q 'class="lbl-sheet" ' <<<"$lbl" && ok "чужой размер → 50 × 30, неизвестные поля отброшены" || bad "size/f не проверяются"
lbl="$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[1]=450&p[4]=100&p[999999]=3")"
[ "$(grep -o 'class="lbl"' <<<"$lbl" | wc -l)" = "500" ] && grep -q 'только 500' <<<"$lbl" && grep -q 'без штрихкода: 1' <<<"$lbl" \
  && ok "не больше 500 наклеек за раз; несуществующий товар пропущен" || bad "лимит 500: $(grep -o 'class="lbl"' <<<"$lbl" | wc -l)"
# Чужой филиал: товар второго филиала не печатается и не отмечается.
qsql0 "INSERT INTO branches (id, name) VALUES (98, 'Smoke branch 711')"
qsql0 "INSERT INTO products (branch_id, model, barcode, sale_price, qty_in_stock) VALUES (98, 'Smoke 711 other', '2000000711005', 1000, 3)"
PO="$(qsql0 "SELECT id FROM products WHERE barcode='2000000711005'")"
lbl="$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[$PO]=2")"
grep -q 'class="lbl"' <<<"$lbl" && bad "товар чужого филиала напечатан" || ok "товар чужого филиала не печатается"
page="$(curl -s -b "$JAR" "$BASE/barcodes?pick=$PO")"
grep -q '"preset":null' <<<"$page" && ! grep -q '2000000711005' <<<"$page" && ok "чужой товар не виден и не отмечается на экране" || bad "чужой товар виден на /barcodes"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/products/$PO/barcode")" = "404" ] && ok "старый адрес наклейки чужого товара — 404" || bad "чужой /products/{id}/barcode не 404"
# Экран: плитки, выбор из ?pick, режимы, размеры.
page="$(curl -s -b "$JAR" "$BASE/barcodes?pick=1,4&n=3")"
[ "$(grep -o '<li class="bc-tile' <<<"$page" | wc -l)" = "20" ] && grep -q '"preset":{"1":3,"4":3}' <<<"$page" && grep -q 'data-mode="manual"' <<<"$page" \
  && grep -q 'name="size" value="50x30" checked' <<<"$page" && ok "экран: 20 плиток, ?pick=1,4&n=3 отмечены по 3, размер 50 × 30" || bad "экран «Штрихкоды» не тот"
# Настройка наклейки запоминается в настройках магазина.
t="$(csrf /barcodes)"
r="$(curl -s -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "size=58x40" --data-urlencode "f[]=name" --data-urlencode "f[]=price" --data-urlencode "f[]=bad" "$BASE/barcodes/settings")"
[ "$(qsql0 "SELECT CONCAT(setting_value) FROM app_settings WHERE setting_key='label_size'")|$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='label_fields'")" = "58x40|name,price" ] \
  && grep -q 'name="size" value="58x40" checked' <<<"$(curl -s -b "$JAR" "$BASE/barcodes")" && grep -q '@page { size: 58mm 40mm' <<<"$(curl -s -g -b "$JAR" "$BASE/barcodes/print?p[1]=1")" \
  && ok "размер и поля запоминаются для магазина ($r)" || bad "настройки наклейки не сохранились: $r"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "size=40x25" "$BASE/barcodes/settings")" = "403" ] || [ "$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='label_size'")" = "58x40" ] \
  && ok "без CSRF настройки не меняются" || bad "настройки наклейки без CSRF"
qsql0 "DELETE FROM app_settings WHERE setting_key IN ('label_size','label_fields')"
# «Создать штрихкоды»: только своим товарам без кода, код — EAN-13 200…, контрольная цифра верна.
qsql0 "INSERT INTO products (branch_id, model, barcode, sale_price, qty_in_stock) VALUES (1, 'Smoke 711 nocode', NULL, 5000, 2), (98, 'Smoke 711 other nocode', NULL, 1, 1)"
PN="$(qsql0 "SELECT id FROM products WHERE model='Smoke 711 nocode'")"; PN2="$(qsql0 "SELECT id FROM products WHERE model='Smoke 711 other nocode'")"
grep -q "bc.make_codes\|без кода: 1" <<<"$(curl -s -b "$JAR" "$BASE/barcodes")" && ok "кнопка «Создать коды · без кода: 1»" || bad "нет кнопки «Создать коды»"
t="$(csrf /barcodes)"
loc="$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" "$BASE/barcodes/generate")"
code="$(qsql0 "SELECT barcode FROM products WHERE id=$PN")"
chk="$(python -c "c='$code';s=sum(int(d)*(3 if i%2 else 1) for i,d in enumerate(c[:12]));print(len(c)==13 and c.startswith('200') and (10-s%10)%10==int(c[12]))" 2>/dev/null)"
[ "$chk" = "True" ] && [ "$loc" = "$BASE/barcodes?pick=$PN" ] && [ -z "$(qsql0 "SELECT COALESCE(barcode, '') FROM products WHERE id=$PN2")" ] \
  && ok "«Создать коды»: $code (EAN-13, контрольная цифра верна), чужой филиал не тронут, товар отмечен" || bad "создание кодов: $code $loc $chk"
qsql0 "DELETE FROM products WHERE id > $P711"; qsql0 "ALTER TABLE products AUTO_INCREMENT = 1"
qsql0 "DELETE FROM branches WHERE id = 98"; qsql0 "ALTER TABLE branches AUTO_INCREMENT = 1"
qsql0 "DELETE FROM activity_log WHERE id > $LOG711"; qsql0 "ALTER TABLE activity_log AUTO_INCREMENT = 1"
[ "$(qsql0 "SELECT COUNT(*) FROM products")" = "$P711" ] || [ "$(qsql0 "SELECT COUNT(*) FROM products WHERE id > $P711")" = "0" ] && ok "уборка 7.11: тестовые товары и филиал удалены" || bad "после 7.11 остались товары"

echo "== Этап 7.12: «Принтер и наклейки» — бумага по умолчанию, наклейки, проверка принтера"
# Цикл прав выше сохранял наклейку (POST /settings/labels без полей) — начинаем с настроек по умолчанию.
# Бумагу, если владелец её уже выбрал, запоминаем и возвращаем в конце.
PAPER_KEEP="$(qsql0 "SELECT CONCAT(setting_key, '=', setting_value) FROM app_settings WHERE setting_key IN ('paper_receipt','paper_zreport','paper_contract')" | tr '\n' ' ')"
qsql0 "DELETE FROM app_settings WHERE setting_key IN ('label_size','label_fields','paper_receipt','paper_zreport','paper_contract')"
LOG712="$(qsql0 "SELECT COALESCE(MAX(id), 0) FROM activity_log")"
page="$(curl -s -b "$JAR" "$BASE/settings?tab=printer")"
grep -q 'action="/settings/printer"' <<<"$page" && [ "$(grep -o 'name="paper\[[a-z]*\]"' <<<"$page" | wc -l)" = "12" ] \
  && grep -q 'name="paper\[receipt\]" value="auto" checked' <<<"$page" && grep -q 'name="paper\[contract\]" value="a4" checked' <<<"$page" \
  && ok "владелец: бумага для чека, смены и договора (Авто / Авто / A4 по умолчанию)" || bad "нет формы бумаги по умолчанию"
grep -q 'action="/settings/labels"' <<<"$page" && grep -q 'name="size" value="50x30" checked' <<<"$page" \
  && grep -q '/settings/printer/test?kind=receipt' <<<"$page" && grep -q '/settings/printer/test?kind=label' <<<"$page" \
  && ok "наклейки 50 × 30 и кнопки «Проверить принтер» в одном месте" || bad "нет наклеек или проверки принтера на экране"
t="$(csrf "/settings?tab=printer")"
loc="$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "paper[receipt]=80" \
  --data-urlencode "paper[zreport]=58" --data-urlencode "paper[contract]=evil" --data-urlencode "paper[other]=a4" "$BASE/settings/printer")"
[ "$(qsql0 "SELECT GROUP_CONCAT(CONCAT(setting_key, '=', setting_value) ORDER BY setting_key) FROM app_settings WHERE setting_key LIKE 'paper\_%'")" = "paper_receipt=80,paper_zreport=58" ] \
  && [ "$loc" = "$BASE/settings?tab=printer" ] && ok "сохранено: чек 80, смена 58; чужое значение и вид отброшены" || bad "бумага не сохранилась: $loc"
[ "$(qsql0 "SELECT COUNT(*) FROM activity_log WHERE id > $LOG712 AND details='paper_receipt=80,paper_zreport=58'")" = "1" ] && ok "в журнале: что поменяли" || bad "нет записи в журнале"
page="$(curl -s -b "$JAR" "$BASE/settings?tab=printer")"
grep -q 'name="paper.receipt." value="80" checked' <<<"$page" && grep -q 'name="paper.zreport." value="58" checked' <<<"$page"   && ok "после сохранения на экране отмечены 80 и 58" || bad "сохранённая бумага не отмечена на экране"
PS="$(qsql0 "SELECT sale_id FROM installment_plans ORDER BY id LIMIT 1")"
grep -q 'data-print-doc="receipt" data-print-default="80"' <<<"$(curl -s -b "$JAR" "$BASE/sales/$PS/receipt")" \
  && grep -q 'data-print-doc="schedule" data-print-default="80"' <<<"$(curl -s -b "$JAR" "$BASE/sales/$PS/schedule")" \
  && grep -q 'data-print-doc="contract" data-print-default="a4"' <<<"$(curl -s -b "$JAR" "$BASE/sales/$PS/contract")" \
  && ok "чек и график открываются на 80 мм, договор — на A4" || bad "печатные страницы не берут бумагу из настроек"
ZS="$(qsql0 "SELECT id FROM cash_shifts ORDER BY id DESC LIMIT 1")"
if [ -n "$ZS" ]; then
  grep -q 'data-print-doc="zreport" data-print-default="58"' <<<"$(curl -s -b "$JAR" "$BASE/cash/shifts/$ZS")" && ok "отчёт по смене — 58 мм" || bad "Z-отчёт не берёт бумагу"
fi
grep -q 'class="print-bar-set" href="/settings?tab=printer"' <<<"$(curl -s -b "$JAR" "$BASE/sales/$PS/receipt")" && ok "на чеке владельцу — ссылка «изменить в настройках»" || bad "нет ссылки на настройки на чеке"
t="$(csrf "/settings?tab=printer")"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$t" --data-urlencode "size=58x40" --data-urlencode "f[]=name" --data-urlencode "f[]=price" "$BASE/settings/labels"
[ "$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='label_size'")|$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='label_fields'")" = "58x40|name,price" ] \
  && grep -q 'name="size" value="58x40" checked' <<<"$(curl -s -b "$JAR" "$BASE/barcodes")" \
  && ok "наклейка 58 × 40 из настроек — та же на экране «Штрихкоды»" || bad "наклейка из настроек не сохранилась"
for k in receipt label; do
  body="$(curl -s -b "$JAR" -w '\n%{http_code}' "$BASE/settings/printer/test?kind=$k")"
  code="${body##*$'\n'}"
  if [ "$code" != "200" ] || grep -qiE '(Fatal error|Warning:|Notice:|Deprecated:)' <<<"$body"; then bad "проверка принтера $k → $code"; continue; fi
  grep -qE '<script>|<script [^>]*>[^<]' <<<"$body" && bad "проверка принтера $k: встроенный скрипт"
  grep -q 'data-theme' <<<"$body" && bad "проверка принтера $k: тёмная тема на печати"
  case $k in
    receipt) grep -q 'class="pt-ruler__svg" width="200mm"' <<<"$body" && grep -q 'class="pt-square"' <<<"$body" && grep -q 'data-code="4006381333931"' <<<"$body" \
               && grep -q 'data-print-doc="receipt" data-print-default="80"' <<<"$body" && grep -q 'class="doc-logo"' <<<"$body" \
               && ok "проверка чекового принтера: линейка 200 мм, квадрат, штрихкод, логотип, бумага 80" || bad "тестовая страница чека не та";;
    label) grep -q '@page { size: 58mm 40mm; margin: 0; }' <<<"$body" && grep -q 'data-pt-frame' <<<"$body" && grep -q 'class="lbl" data-code="4006381333931"' <<<"$body" \
               && grep -q 'class="lbl-sheet pt-lsheet f-name f-price"' <<<"$body" \
               && ok "проверка принтера наклеек: @page 58 × 40, рамка с линейкой, образец наклейки" || bad "тестовая страница наклейки не та";;
  esac
done
# Кассир: бумагу только видит; наклейки и проверка — по labels.print.
CJAR="$(mktemp)"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login"
page="$(curl -s -b "$CJAR" "$BASE/settings?tab=printer")"
! grep -q 'action="/settings/printer"' <<<"$page" && grep -q 'data-paper-now="receipt">80' <<<"$page" && grep -q 'action="/settings/labels"' <<<"$page" \
  && ok "кассир: бумага только для чтения (80 мм), наклейки — может" || bad "кассир на «Принтер и наклейки» видит не то"
t="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/settings?tab=printer" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
code="$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" --data-urlencode "_csrf=$t" --data-urlencode "paper[receipt]=a4" "$BASE/settings/printer")"
[ "$code" = "403" ] && [ "$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='paper_receipt'")" = "80" ] && ok "кассир POST /settings/printer → 403, бумага не изменилась" || bad "кассир поменял бумагу: $code"
grep -q 'print-bar-set' <<<"$(curl -s -b "$CJAR" "$BASE/sales/$PS/receipt")" && bad "кассиру видна ссылка на настройки бумаги" || ok "кассиру на чеке ссылки на настройки нет"
[ "$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE/settings/printer/test?kind=receipt")" = "200" ] && ok "кассир: проверка чекового принтера открывается" || bad "кассиру не открылась проверка принтера"
rm -f "$CJAR"
code="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" --data-urlencode "paper[receipt]=a4" "$BASE/settings/printer")"
[ "$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='paper_receipt'")" = "80" ] && ok "без CSRF бумага не меняется ($code)" || bad "бумага изменилась без CSRF"
[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/settings/printer/test?kind=receipt")" = "302" ] && ok "без входа проверка принтера → вход" || bad "проверка принтера открыта без входа"
qsql0 "DELETE FROM app_settings WHERE setting_key IN ('label_size','label_fields','paper_receipt','paper_zreport','paper_contract')"
for kv in $PAPER_KEEP; do qsql0 "INSERT INTO app_settings (setting_key, setting_value) VALUES ('${kv%%=*}', '${kv#*=}')"; done
qsql0 "DELETE FROM activity_log WHERE id > $LOG712"; qsql0 "ALTER TABLE activity_log AUTO_INCREMENT = 1"
grep -q 'data-print-default="auto"' <<<"$(curl -s -b "$JAR" "$BASE/sales/$PS/receipt")" || [ -n "$PAPER_KEEP" ] && ok "уборка 7.12: настройки бумаги и наклейки возвращены" || bad "после 7.12 осталась бумага"

echo "== Этап 7.13: вход «Владелец / Сотрудник», PIN, «этот компьютер»"
LOG713="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM activity_log")"
# С 7.14 по сети до входа доходит только разрешённое устройство. Проверки ниже смотрят, что и ему имена и PIN закрыты:
# включаем доступ и заводим тестовое устройство (ключ — только в этом прогоне), потом всё возвращаем (lan_reset).
DEV_FROM="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM devices")"
LAN_WAS="$(qsql0 "SELECT COALESCE(MAX(setting_value),'') FROM app_settings WHERE setting_key='lan_enabled'")"
lan_reset() {
  qsql0 "DELETE FROM devices WHERE id > $DEV_FROM"; qsql0 "ALTER TABLE devices AUTO_INCREMENT = 1"
  qsql0 "DELETE FROM app_settings WHERE setting_key='lan_enabled'"
  [ -z "$LAN_WAS" ] || qsql0 "INSERT INTO app_settings (setting_key, setting_value) VALUES ('lan_enabled', '$LAN_WAS')"
}
LANKEY="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
qsql0 "INSERT INTO devices (name, status, claimed, key_hash, decided_at) VALUES ('smoke', 'allowed', 1, '$(printf '%s' "$LANKEY" | sha256sum | cut -d' ' -f1)', NOW())"
qsql0 "REPLACE INTO app_settings (setting_key, setting_value) VALUES ('lan_enabled', '1')"
P_ID="$(qsql0 "SELECT id FROM users WHERE username='$CASH_LOGIN'")"
P_NAME="$(qsql0 "SELECT full_name FROM users WHERE id=$P_ID")"
O_ID="$(qsql0 "SELECT id FROM users WHERE username='$USER_LOGIN'")"
PIN_KEEP="$(qsql0 "SELECT COUNT(*) FROM users WHERE pin_hash IS NOT NULL")"
[ "$PIN_KEEP" = "0" ] && ok "до проверки PIN ни у кого нет" || bad "в базе уже есть PIN ($PIN_KEEP) — проверка их сотрёт у $CASH_LOGIN"
page="$(curl -s "$BASE/login")"
[ "$(grep -o 'class="login-role ' <<<"$page" | wc -l)" = "2" ] && ! grep -q 'type="password"' <<<"$page" && ! grep -q "$P_NAME" <<<"$page" \
  && ok "шаг 1: две плитки, без имён и пароля" || bad "шаг 1 входа не тот"
[ "$(grep -o 'aria-pressed="true" lang="ru"' <<<"$page" | wc -l)" = "1" ] && grep -q 'action="/lang/uz"' <<<"$page" && ok "язык RU / UZ на входе" || bad "нет кнопок языка на входе"
page="$(curl -s "$BASE/login?as=staff")"
grep -q "$P_NAME" <<<"$page" && grep -q 'u=other' <<<"$page" && ! grep -q "\"$CASH_LOGIN\"" <<<"$page" && ! grep -qi "$USER_LOGIN" <<<"$page" \
  && ok "«Сотрудник»: имена есть, логинов и владельца нет" || bad "плитки сотрудников не те"
curl -s "$BASE/login?as=staff&u=$P_ID" | grep -q 'name="password"' && ok "без PIN у сотрудника поле пароля" || bad "нет поля пароля у сотрудника"
hdr_bad=""
for h in "X-Forwarded-For: 127.0.0.1" "X-Real-IP: 127.0.0.1" "Forwarded: for=127.0.0.1" "Host: 192.168.1.10:8080" "Host: evil.example"; do
  page="$(curl -s -b "device_key=$LANKEY" -H "$h" "$BASE/login?as=staff&u=$P_ID")"
  { grep -q "$P_NAME" <<<"$page" || grep -q 'login-person\|login-role' <<<"$page" || ! grep -q 'id="username"' <<<"$page"; } && hdr_bad="$hdr_bad [$h]"
done
[ -z "$hdr_bad" ] && ok "с чужим Host и заголовком посредника — только логин и пароль, имён нет" || bad "имена видны:$hdr_bad"

# PIN задаёт только владелец.
set_pin() {  # банка, номер сотрудника, поля…
  local jar="$1" id="$2" tok; shift 2
  tok="$(curl -s -b "$jar" -c "$jar" "$BASE/sales/create" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
  curl -s -o /dev/null -w '%{http_code}' -b "$jar" -c "$jar" --data-urlencode "_csrf=$tok" "$@" "$BASE/settings/users/$id/pin"
}
has_pin() { qsql0 "SELECT COUNT(*) FROM users WHERE id=$1 AND pin_hash IS NOT NULL"; }
set_pin "$JAR" "$P_ID" --data-urlencode "pin=1234" >/dev/null
set_pin "$JAR" "$P_ID" --data-urlencode "pin=25a0" >/dev/null
[ "$(has_pin "$P_ID")" = "0" ] && ok "простой PIN и PIN с буквой не приняты" || bad "принят плохой PIN"
set_pin "$JAR" "$O_ID" --data-urlencode "pin=2580" >/dev/null
[ "$(has_pin "$O_ID")" = "0" ] && ok "владельцу PIN не задаётся" || bad "владельцу задан PIN"
curl -s -o /dev/null -b "$JAR" --data-urlencode "pin=2580" "$BASE/settings/users/$P_ID/pin"
[ "$(has_pin "$P_ID")" = "0" ] && ok "без CSRF PIN не задаётся" || bad "PIN задан без CSRF"
CJAR="$(mktemp)"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
# Выбрал «Владелец», а логин кассира: прав это не прибавляет.
loc="$(curl -s -o /dev/null -w '%{redirect_url}' -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "as=owner" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login")"
code="$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE/settings/activity")"
case "$loc" in *dashboard*) [ "$code" = "403" ] && ok "выбор «Владелец» с логином кассира прав не даёт (журнал 403)" || bad "кассир через «Владелец» видит журнал: $code";; *) bad "вход кассира через «Владелец»: $loc";; esac
code="$(set_pin "$CJAR" "$P_ID" --data-urlencode "pin=2580")"
[ "$code" = "403" ] && [ "$(has_pin "$P_ID")" = "0" ] && ok "кассир POST /settings/users/N/pin → 403" || bad "кассир задал себе PIN: $code"
rm -f "$CJAR"
code="$(set_pin "$JAR" "$P_ID" --data-urlencode "pin=2580")"
[ "$code" = "302" ] && [ "$(qsql0 "SELECT LEFT(pin_hash,4) FROM users WHERE id=$P_ID")" = '$2y$' ] && ok "владелец задал PIN — в базе bcrypt-хеш" || bad "PIN не сохранён: $code"
page="$(curl -s "$BASE/login?as=staff&u=$P_ID")"
grep -q 'name="pin"' <<<"$page" && ! grep -q 'name="password"' <<<"$page" && curl -s "$BASE/login?as=staff&u=$P_ID&by=password" | grep -q 'name="password"' \
  && ok "у сотрудника с PIN — поле PIN, «по паролю» — поле пароля" || bad "поле PIN на входе не то"

try_login() {  # [-H заголовок] поля… → куда перенаправили
  local jar tok; jar="$(mktemp)"
  printf 'localhost\tFALSE\t/\tFALSE\t0\tdevice_key\t%s\n' "$LANKEY" > "$jar"
  tok="$(curl -s -b "$jar" -c "$jar" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
  curl -s -o /dev/null -w '%{redirect_url}' -b "$jar" -c "$jar" --data-urlencode "_csrf=$tok" --data-urlencode "as=staff" "$@" "$BASE/login"
  rm -f "$jar"
}
case "$(try_login --data-urlencode "user_id=$P_ID" --data-urlencode "pin=2580")" in */dashboard) ok "вход плиткой по PIN";; *) bad "PIN не пустил";; esac
case "$(try_login --data-urlencode "user_id=$P_ID" --data-urlencode "password=$CASH_PASS")" in */dashboard) ok "вход плиткой по паролю";; *) bad "пароль с плитки не пустил";; esac
case "$(try_login -H "X-Forwarded-For: 127.0.0.1" --data-urlencode "user_id=$P_ID" --data-urlencode "pin=2580")" in */login) ok "PIN через посредника не действует";; *) bad "PIN через посредника пустил";; esac
case "$(try_login -H "X-Forwarded-For: 127.0.0.1" --data-urlencode "user_id=$P_ID" --data-urlencode "password=$CASH_PASS")" in */login) ok "номер сотрудника по сети не принимается даже с верным паролем";; *) bad "номер сотрудника принят по сети";; esac
case "$(try_login --data-urlencode "user_id=$O_ID" --data-urlencode "password=$USER_PASS")" in */login) ok "владелец номером не входит — только логином";; *) bad "владелец вошёл номером";; esac
[ "$(qsql0 "SELECT pin_failed + failed_logins FROM users WHERE id=$P_ID")" = "0" ] && ok "отказы по сети попыток не тратят" || bad "счётчики ошибок выросли"

# Настоящий запрос не с этого компьютера: соседний контейнер сети Docker (как телефон в сети), Host подделан.
lan="$(docker compose exec -T -e LANKEY="$LANKEY" bot php <<'PHP' 2>/dev/null | tr -d '\r'
<?php
$go = function (string $path, ?array $post, string $cookie): array {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'method' => $post === null ? 'GET' : 'POST',
        'header' => "Host: localhost\r\nCookie: device_key=" . getenv('LANKEY') . "; $cookie\r\nContent-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($post ?? [])]]);
    $body = (string) file_get_contents('http://app:8000' . $path, false, $ctx);
    return [$body, implode("\n", $http_response_header)];
};
[$body, $head] = $go('/login?as=staff&u=3', null, '');
preg_match('/Set-Cookie: ([^;]+)/', $head, $c);
preg_match('/name="_csrf" value="([^"]+)"/', $body, $t);
[, $head2] = $go('/login', ['_csrf' => $t[1] ?? '', 'as' => 'staff', 'user_id' => '3', 'pin' => '2580'], $c[1] ?? '');
preg_match('/Location: (\S+)/', $head2, $l);
echo (preg_match('/login-person|login-role|user_id/', $body) ? 'names' : 'clean'), ' ', substr_count($body, 'id="username"'), ' ', $l[1] ?? '-';
PHP
)"
[ "$lan" = "clean 1 /login" ] && ok "с другого адреса сети (Host: localhost): имён нет, верный PIN не пускает" || bad "запрос из сети: «$lan»"

for i in 1 2 3 4; do try_login --data-urlencode "user_id=$P_ID" --data-urlencode "pin=9999" >/dev/null; done
case "$(try_login --data-urlencode "user_id=$P_ID" --data-urlencode "pin=9999")" in */login\?as=staff\&u="$P_ID") ok "неверный PIN — обратно к тому же сотруднику";; *) bad "после неверного PIN не тот адрес";; esac
case "$(try_login --data-urlencode "user_id=$P_ID" --data-urlencode "pin=2580")" in */dashboard) bad "после 5 ошибок верный PIN пустил";; *) ok "5 ошибок — верный PIN не пускает (каждый раз новый сеанс)";; esac
[ "$(qsql0 "SELECT COUNT(*) FROM activity_log WHERE id > $LOG713 AND action='pin_locked' AND user_id=$P_ID")" = "1" ] && ok "блокировка PIN — в журнале" || bad "нет записи о блокировке PIN"
case "$(try_login --data-urlencode "user_id=$P_ID" --data-urlencode "password=$CASH_PASS")" in */dashboard) ok "паролем во время паузы войти можно";; *) bad "пароль во время паузы PIN не пустил";; esac
curl -s -b "$JAR" "$BASE/settings?tab=staff&user=$P_ID" | grep -q 'name="remove" value="1"' && ok "в настройках: «Убрать PIN»" || bad "нет «Убрать PIN»"
set_pin "$JAR" "$P_ID" --data-urlencode "remove=1" >/dev/null
[ "$(has_pin "$P_ID")" = "0" ] && ok "владелец убрал PIN" || bad "PIN не убран"
[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/products/search?ids=1")" = "302" ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/clients/search?id=1")" = "302" ] \
  && ok "без входа товары и клиент по номеру закрыты" || bad "поиск по номеру открыт без входа"
curl -s -b "$JAR" "$BASE/products/search?ids=1,2" | grep -q '"qty_in_stock"' && ok "товары корзины по номерам отдаются" || bad "products/search?ids не отвечает"
qsql0 "UPDATE users SET pin_hash=NULL, pin_failed=0, pin_locked_until=NULL WHERE id=$P_ID"
qsql0 "DELETE FROM activity_log WHERE id > $LOG713 AND action IN ('login','pin_set','pin_removed','pin_locked')"; qsql0 "ALTER TABLE activity_log AUTO_INCREMENT = 1"
[ "$(qsql0 "SELECT COUNT(*) FROM users WHERE pin_hash IS NOT NULL OR pin_failed > 0")" = "$PIN_KEEP" ] && ok "уборка 7.13: тестового PIN нет" || bad "после 7.13 остался PIN"

echo "== Этап 7.14: доступ с телефона — заявка, «Разрешить», вход, «Отключить»"
# «Телефон» — запрос с адресом сети в Host: такой запрос программа не считает этим компьютером, а адрес соединения
# (шлюз Docker) — частный. Порт при этом открыт только на 127.0.0.1. Ниже — ещё и настоящий сосед по сети Docker.
lan_reset                                   # тестовое устройство блока 7.13 больше не нужно
LOG714="$(qsql0 "SELECT COALESCE(MAX(id),0) FROM activity_log")"
NET_JSON="storage/net/lan.json"; NET_KEEP=""; [ -f "$NET_JSON" ] && { NET_KEEP="$(mktemp)"; cp "$NET_JSON" "$NET_KEEP"; }
PJAR="$(mktemp)"
PHONE_UA="Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile Safari"
ph() { curl -s -b "$PJAR" -c "$PJAR" -A "$PHONE_UA" -H "Host: 192.168.50.10:8080" -H "Accept: text/html" "$@"; }
jcsrf() { curl -s -b "$1" -c "$1" "$BASE/sales/create" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
owner_post() { local p="$1"; shift; curl -s -w ' %{http_code}' -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$(jcsrf "$JAR")" --data-urlencode "ajax=1" "$@" "$BASE$p"; }
page="$(ph -w '\n%{http_code}' "$BASE/login")"
[ "${page##*$'\n'}" = "403" ] && grep -q 'data-device-state="off"' <<<"$page" && ! grep -q 'id="username"' <<<"$page" && [ "$(qsql0 "SELECT COUNT(*) FROM devices WHERE id > $DEV_FROM")" = "0" ] \
  && ok "по умолчанию выключено: по сети 403 без входа, заявок нет" || bad "выключенный доступ: ${page##*$'\n'}"
codes=""
for f in /assets/css/app.css /uploads/products/demo_1.jpg /assets/js/app.js /manifest.json /brand/mark.svg; do codes="$codes$(ph -o /dev/null -w '%{http_code} ' "$BASE$f")"; done
[ "$codes" = "403 403 403 403 403 " ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/assets/css/app.css")" = "200" ] && ok "стили, фото, manifest по сети закрыты, на этом компьютере открыты" || bad "файлы по сети: $codes"

CJAR="$(mktemp)"
CTOKEN="$(curl -s -b "$CJAR" -c "$CJAR" "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
curl -s -o /dev/null -b "$CJAR" -c "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login"
CTOKEN="$(jcsrf "$CJAR")"
codes=""
for p in /settings/lan /settings/devices/1/allow /settings/devices/1/block /settings/devices/1/rename /settings/devices/1/delete; do
  codes="$codes$(curl -s -o /dev/null -w '%{http_code} ' -b "$CJAR" --data-urlencode "_csrf=$CTOKEN" --data-urlencode "on=1" "$BASE$p")"
done
codes="$codes$(curl -s -o /dev/null -w '%{http_code}' -b "$CJAR" "$BASE/settings/devices/pending")"
[ "$codes" = "403 403 403 403 403 403" ] && ok "кассиру всё про устройства — 403" || bad "кассир и устройства: $codes"
codes=""
for p in /settings/lan /settings/devices/1/allow /settings/devices/1/block /settings/devices/1/rename /settings/devices/1/delete; do
  codes="$codes$(curl -s -o /dev/null -w '%{http_code} ' -b "$JAR" --data-urlencode "on=1" "$BASE$p")"
done
[ "$codes" = "419 419 419 419 419 " ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/settings/devices/pending")" = "401" ] && ok "без CSRF — 419, заявки без входа — 401" || bad "CSRF: $codes"
rm -f "$CJAR"

out="$(owner_post /settings/lan --data-urlencode "on=1")"
grep -q '"ok":true.* 200$' <<<"$out" && [ "$(qsql0 "SELECT setting_value FROM app_settings WHERE setting_key='lan_enabled'")" = "1" ] && grep -q '"enabled": true' storage/net/lan.json \
  && ok "владелец включил: настройка и storage/net/lan.json" || bad "включение: $out"
curl -s -b "$JAR" "$BASE/dashboard" | grep -q 'id="deviceAsk"' && ok "у владельца на этом компьютере есть окно заявок" || bad "нет окна заявок"

# Фоновые запросы заявку не создают, страница — создаёт.
curl -s -o /dev/null -H "Host: 192.168.50.10:8080" "$BASE/dashboard"; ph -o /dev/null -H "Sec-Fetch-Dest: image" "$BASE/x"; ph -o /dev/null -d "a=1" "$BASE/login"
[ "$(qsql0 "SELECT COUNT(*) FROM devices WHERE id > $DEV_FROM")" = "0" ] && ok "картинка, скрипт и POST заявку не создают" || bad "лишняя заявка"
page="$(ph -D - "$BASE/login")"
CODE="$(grep -o 'id="deviceCode">[0-9]*' <<<"$page" | grep -o '[0-9]*$')"
SHOP="$(curl -s "$BASE/login" | grep -o '<div class="brand-name">[^<]*' | head -1 | sed 's/.*>//')"
grep -q ' 403 ' <<<"$page" && [ ${#CODE} = 4 ] && grep -qi 'set-cookie: device_key=[a-f0-9]\{64\};.*httponly.*samesite=lax' <<<"$page" && ! grep -qi 'set-cookie: PHPSESSID' <<<"$page" \
  && ok "новый телефон: 403, страница ожидания, 4 цифры, ключ HttpOnly, сеанса нет" || bad "страница ожидания: код «$CODE»"
{ [ -n "$SHOP" ] && grep -qF "$SHOP" <<<"$page"; } || grep -q 'id="username"\|app.css' <<<"$page" && bad "на странице ожидания лишнее" || ok "названия магазина и входа на странице ожидания нет"
ph -H "Accept-Language: uz" "$BASE/" | grep -q '<html lang="uz">' && ph "$BASE/?lang=uz" | grep -q "ruxsatini kutyapmiz" && ok "страница ожидания на узбекском" || bad "страница ожидания не на uz"
[ "$(qsql0 "SELECT COUNT(*) FROM devices WHERE id > $DEV_FROM")" = "1" ] && ok "обновление страницы новых заявок не создаёт" || bad "заявок больше одной"
grep -q '"pending"' <<<"$(ph "$BASE/device/status")" && [ "$(ph -o /dev/null -w '%{http_code}' "$BASE/assets/css/app.css")" = "403" ] \
  && [ "$(ph -o /dev/null -w '%{http_code}' "$BASE/assets/js/device-wait.js")" = "200" ] && ok "ждём: статус pending, файлы закрыты, скрипт ожидания открыт" || bad "статус ожидания не тот"
DEV_ID="$(qsql0 "SELECT MAX(id) FROM devices")"
grep -q "\"id\":$DEV_ID,\"name\":\"iPhone\",\"code\":\"$CODE\"" <<<"$(curl -s -b "$JAR" "$BASE/settings/devices/pending")" && ok "у владельца — та же заявка с теми же цифрами" || bad "заявки у владельца нет"
out="$(owner_post "/settings/devices/$DEV_ID/allow" --data-urlencode "code=0000")"
grep -q '"ok":false.* 409$' <<<"$out" && ok "«Разрешить» с чужими цифрами — 409" || bad "чужие цифры: $out"
OLD_KEY="$(grep device_key "$PJAR" | awk '{print $NF}')"
out="$(owner_post "/settings/devices/$DEV_ID/allow" --data-urlencode "code=$CODE")"
grep -q '"ok":true.* 200$' <<<"$out" && ok "владелец разрешил" || bad "разрешение: $out"
[ "$(ph -o /dev/null -w '%{http_code}' "$BASE/assets/css/app.css")" = "403" ] && [ "$(ph -o /dev/null -w '%{http_code}' "$BASE/login")" = "302" ] \
  && [ "$(qsql0 "SELECT claimed FROM devices WHERE id=$DEV_ID")" = "1" ] && ok "обмен ключа: до него файлы закрыты, открытие страницы меняет ключ" || bad "ключ не обменян"
NEW_KEY="$(grep device_key "$PJAR" | awk '{print $NF}')"
[ -n "$NEW_KEY" ] && [ "$NEW_KEY" != "$OLD_KEY" ] && [ "$(qsql0 "SELECT key_hash FROM devices WHERE id=$DEV_ID")" = "$(printf '%s' "$NEW_KEY" | sha256sum | cut -d' ' -f1)" ] \
  && ok "выдан новый ключ, в базе только его sha256" || bad "ключ не сменился"
code="$(curl -s -b "device_key=$OLD_KEY" -H "Host: 192.168.50.10:8080" "$BASE/device/status")"
grep -q '"new"' <<<"$code" && ok "временный ключ больше не действует" || bad "временный ключ жив: $code"
page="$(ph "$BASE/login?as=staff")"
grep -q 'id="username"' <<<"$page" && ! grep -q 'login-person\|login-role' <<<"$page" && [ "$(ph -o /dev/null -w '%{http_code}' "$BASE/assets/css/app.css")" = "200" ] \
  && ok "разрешённый телефон: логин и пароль, имён нет, файлы открыты" || bad "вход на разрешённом телефоне не тот"
PTOKEN="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
loc="$(ph -o /dev/null -w '%{redirect_url}' --data-urlencode "_csrf=$PTOKEN" --data-urlencode "username=$USER_LOGIN" --data-urlencode "password=$USER_PASS" "$BASE/login")"
case "$loc" in */dashboard) ok "владелец вошёл с телефона";; *) bad "вход с телефона: $loc";; esac
page="$(ph "$BASE/settings?tab=phone")"
PTOKEN="$(grep -o 'name="_csrf" value="[^"]*"' <<<"$page" | head -1 | sed 's/.*value="//;s/"$//')"
grep -q "/settings/devices/$DEV_ID/block" <<<"$page" && ! grep -q 'id="deviceAsk"\|/allow"' <<<"$page" \
  && [ "$(ph -o /dev/null -w '%{http_code}' --data-urlencode "_csrf=$PTOKEN" --data-urlencode "ajax=1" --data-urlencode "code=$CODE" "$BASE/settings/devices/$DEV_ID/allow")" = "403" ] \
  && [ "$(ph -o /dev/null -w '%{http_code}' --data-urlencode "_csrf=$PTOKEN" --data-urlencode "ajax=1" --data-urlencode "on=1" "$BASE/settings/lan")" = "403" ] \
  && [ "$(ph -o /dev/null -w '%{http_code}' "$BASE/settings/devices/pending")" = "403" ] \
  && ok "с телефона владелец не может ни включить, ни разрешить (403)" || bad "с телефона можно открыть доступ"
SID="$(grep PHPSESSID "$PJAR" | awk '{print $NF}')"
[ "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "PHPSESSID=$SID" "$BASE/dashboard")" = "302 $BASE/login" ] && ok "сеанс телефона на другом устройстве не действует" || bad "сеанс телефона сработал не на нём"
# После этой проверки сеанс закрыт — входим снова и отключаем устройство.
PTOKEN="$(ph "$BASE/login" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')"
ph -o /dev/null --data-urlencode "_csrf=$PTOKEN" --data-urlencode "username=$CASH_LOGIN" --data-urlencode "password=$CASH_PASS" "$BASE/login"
was="$(ph -o /dev/null -w '%{http_code}' "$BASE/sales/create")"
out="$(owner_post "/settings/devices/$DEV_ID/block")"
now="$(ph -w '\n%{http_code}' "$BASE/sales/create")"
[ "$was" = "200" ] && grep -q '"ok":true' <<<"$out" && [ "${now##*$'\n'}" = "403" ] && grep -q 'data-device-state="blocked"' <<<"$now" && [ "$(ph -o /dev/null -w '%{http_code}' "$BASE/assets/css/app.css")" = "403" ] \
  && ok "«Отключить» — следующий же запрос вошедшего кассира 403" || bad "после «Отключить»: было $was, стало ${now##*$'\n'}"
ph -o /dev/null -X POST "$BASE/device/request"
[ "$(qsql0 "SELECT status FROM devices WHERE id=$DEV_ID")" = "blocked" ] && ok "сразу попросить снова нельзя (10 минут)" || bad "отключённое устройство сразу попросилось"

# Настоящий сосед по сети (контейнер bot): без ключа, с подделанными заголовками и из-под чужого Host.
lan="$(docker compose exec -T bot php <<'PHP' 2>/dev/null | tr -d '\r'
<?php
$out = [];
foreach ([['/login', 'Host: localhost'], ['/dashboard', "Host: 127.0.0.1:8080\r\nX-Forwarded-For: 127.0.0.1\r\nX-Real-IP: 127.0.0.1"],
          ['/assets/css/app.css', 'Host: localhost'], ['/uploads/products/demo_1.jpg', 'Host: localhost'], ['/UPLOADS/../assets/js/app.js', 'Host: localhost'],
          ['/setup', 'Host: localhost'], ['/settings/backup.sql', 'Host: localhost']] as [$path, $head]) {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'header' => $head . "\r\n"]]);
    $body = (string) file_get_contents('http://app:8000' . $path, false, $ctx);
    $out[] = explode(' ', $http_response_header[0])[1] . (strlen($body) > 200 ? '!' : '');
}
echo implode(' ', $out);
PHP
)"
[ "$lan" = "403 403 403 403 403 403 403" ] && ok "сосед по сети с Host: localhost и X-Forwarded-For — везде 403" || bad "сосед по сети: «$lan»"
out="$(owner_post /settings/lan --data-urlencode "on=0")"
grep -q '"ok":true' <<<"$out" && grep -q '"enabled": false' storage/net/lan.json && grep -q '"off"' <<<"$(ph "$BASE/device/status")" && ok "выключили — по сети снова закрыто всем" || bad "выключение: $out"
[ "$(qsql0 "SELECT GROUP_CONCAT(DISTINCT action ORDER BY action) FROM activity_log WHERE id > $LOG714 AND (action LIKE 'lan\_%' OR action LIKE 'device\_%')")" = "device_allow,device_block,lan_off,lan_on" ] \
  && ok "включение, разрешение, отключение — в журнале" || bad "в журнале не всё про устройства"
owner_post "/settings/devices/$DEV_ID/delete" >/dev/null
rm -f "$PJAR"
lan_reset
if [ -n "$NET_KEEP" ]; then mv "$NET_KEEP" "$NET_JSON"; else rm -f "$NET_JSON"; fi
qsql0 "DELETE FROM activity_log WHERE id > $LOG714 AND (action = 'login' OR action LIKE 'lan\_%' OR action LIKE 'device\_%')"; qsql0 "ALTER TABLE activity_log AUTO_INCREMENT = 1"
[ "$(qsql0 "SELECT COUNT(*) FROM devices WHERE id > $DEV_FROM")" = "0" ] && [ "$(qsql0 "SELECT COALESCE(MAX(setting_value),'') FROM app_settings WHERE setting_key='lan_enabled'")" = "$LAN_WAS" ] \
  && ok "уборка 7.14: тестовых устройств нет, выключатель как был" || bad "после 7.14 остались следы"

echo "== Уборка: тестовая продажа и смена не остаются в базе"
# Иначе каждый прогон оставлял в демо-базе чек, возврат и закрытую смену (этап 5.6). QARZ_SMOKE_KEEP=1 — оставить.
if [ "${QARZ_SMOKE_KEEP:-0}" = "1" ]; then
  echo "  [SKIP] QARZ_SMOKE_KEEP=1 — продажа №${SALE_ID:-—} и смена №${SHIFT:-—} оставлены"
elif [ -n "${SALE_ID:-}${SHIFT:-}" ]; then
  out="$(docker compose exec -T app php tests/purge_test_traces.php --sales="${SALE_ID:-}" --shifts="${SHIFT:-}" --apply 2>&1)"
  grep -q 'Удалено' <<<"$out" && ok "продажа №${SALE_ID:-—} и смена №${SHIFT:-—} удалены, база сходится" || bad "уборка: $out"
fi

echo "== Лог PHP"
if docker compose logs app 2>&1 | grep -qiE 'PHP (Warning|Notice|Deprecated|Fatal)'; then
  bad "в логе есть предупреждения PHP:"; docker compose logs app 2>&1 | grep -iE 'PHP (Warning|Notice|Deprecated|Fatal)' | sort | uniq -c | head -20
else ok "предупреждений нет"; fi

echo
[ $FAIL -eq 0 ] && echo "ИТОГ: всё прошло" || echo "ИТОГ: есть проблемы"
exit $FAIL
