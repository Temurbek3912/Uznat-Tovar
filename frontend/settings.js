/* Экран «Настройки» (settings.html): язык, тема, переключатель страницы «Узнать товар», вход владельца и администратора.
   Разделы (редизайн 2026-12-16): «Общие», «Вход и безопасность», «Магазин», «Резервные копии», «ИИ-помощник» — вкладки (role=tablist/tab/tabpanel);
   раздел, все группы которого скрыты (нет прав или сервер не прислал данные), в меню разделов не показывается; выбранный раздел — в адресе (#/security). Настройки хранятся на этом устройстве (localStorage),
   сервер им не нужен, поэтому страница работает без входа; вход (токен, запросы) ведёт общий модуль Auth (auth.js), здесь только форма и состояние. Как у identify.js и products.js: страница только подключает файлы и вызывает Settings.start(window); логика здесь и проверяется на настоящей разметке
   (tools/settings_smoke_test.js). Переключатель «Узнавать сама» пишет в тот же ключ, что и сама страница «Узнать товар» (identify_settings),
   с теми же правилами разбора. Данные в разметку строкой не попадают: только textContent / setAttribute. */
(function (root, factory) {
  "use strict";
  var api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  else root.Settings = api;
})(typeof window !== "undefined" ? window : globalThis, function () {
  "use strict";

  var SETTINGS_KEY = "identify_settings";

  /** Те же правила, что у Identify.cleanSettings (тест следит, чтобы они не разошлись): автоузнавание по умолчанию включено; лишние поля старых записей отбрасываются. */
  function cleanSettings(raw) {
    var out = { auto: true };
    if (raw && typeof raw === "object" && typeof raw.auto === "boolean") out.auto = raw.auto;
    return out;
  }

  function start(win, options) {
    options = options || {};
    var doc = win.document, I18N = win.I18N, Auth = win.Auth, Icons = win.Icons, Theme = win.Theme;
    var $ = function (id) { return doc.getElementById(id); };
    var t = function (key, params) { return I18N.t(key, params); };
    var report = options.onError || function (e) { if (win.console && win.console.error) win.console.error(e); };
    var guard = function (fn) { return function () { var r = fn.apply(null, arguments); if (r && r.catch) r.catch(report); return r; }; };
    var auth = Auth.create(win);

    function clear(el) { while (el.firstChild) el.removeChild(el.firstChild); }
    function hide(el, hidden) { if (hidden) el.setAttribute("hidden", ""); else el.removeAttribute("hidden"); }
    // Группа настроек показана или скрыта — меню разделов пересчитывается (раздел без видимых групп из меню убирается).
    function setHidden(el, hidden) { hide(el, hidden); if ((" " + (el.className || "") + " ").indexOf(" settings__group ") !== -1) syncSections(); }

    // ----- разделы-вкладки. wanted — что выбрал человек (или адрес #/раздел); если раздел сейчас недоступен — показываем «Общие»,
    // а когда он появится (пришли права и данные с сервера) — открываем его.
    var SECTIONS = ["general", "security", "shop", "backup", "ai"];
    var nav = { wanted: "general", current: null };
    function tabOf(id) { return $("tab-" + id); }
    function panelOf(id) { return $("sec-" + id); }
    function sectionFromHash() {
      var m = /^#\/?([a-z]+)$/.exec(String((win.location && win.location.hash) || ""));
      return m && SECTIONS.indexOf(m[1]) !== -1 ? m[1] : null;
    }
    function sectionShown(id) {
      var panel = panelOf(id);
      if (!panel) return false;
      return Array.prototype.some.call(panel.querySelectorAll(".settings__group"), function (g) { return !g.hasAttribute("hidden"); });
    }
    function showSection(id, opts) {
      opts = opts || {};
      nav.current = id;
      SECTIONS.forEach(function (s) {
        var tab = tabOf(s), panel = panelOf(s), on = s === id;
        if (!tab || !panel) return;
        tab.setAttribute("aria-selected", on ? "true" : "false");
        tab.setAttribute("tabindex", on ? "0" : "-1");
        hide(panel, !on);
      });
      var tab = tabOf(id);
      if (opts.focus && tab && tab.focus) tab.focus();
      if (opts.reveal && tab && tab.scrollIntoView) { try { tab.scrollIntoView({ block: "nearest", inline: "nearest" }); } catch (e) { /* старый браузер */ } }
    }
    function syncSections() {
      if (!tabOf("general")) return;                               // старая разметка без вкладок
      SECTIONS.forEach(function (s) { hide(tabOf(s), s !== "general" && !sectionShown(s)); });
      var target = nav.wanted === "general" || sectionShown(nav.wanted) ? nav.wanted : "general";
      if (target !== nav.current) showSection(target, { reveal: target !== "general" });
    }
    function chooseSection(id, focus) {
      nav.wanted = id;
      var hash = "#/" + id;
      try {
        if (win.history && typeof win.history.replaceState === "function") win.history.replaceState(null, "", hash);
        else if (win.location) win.location.hash = hash;
      } catch (e) { /* адрес не меняется — раздел всё равно открыт */ }
      showSection(id, { focus: focus, reveal: true });
    }
    function visibleTabs() { return SECTIONS.filter(function (s) { return tabOf(s) && !tabOf(s).hasAttribute("hidden"); }); }
    function onTabKey(evt) {
      var list = visibleTabs(), i = list.indexOf(nav.current), next = null;
      if (evt.key === "ArrowRight" || evt.key === "ArrowDown") next = list[(i + 1) % list.length];
      else if (evt.key === "ArrowLeft" || evt.key === "ArrowUp") next = list[(i - 1 + list.length) % list.length];
      else if (evt.key === "Home") next = list[0];
      else if (evt.key === "End") next = list[list.length - 1];
      if (!next) return;
      if (evt.preventDefault) evt.preventDefault();
      chooseSection(next, true);
    }
    function initSections() {
      if (!tabOf("general")) return;
      nav.wanted = sectionFromHash() || "general";
      SECTIONS.forEach(function (s) { tabOf(s).addEventListener("click", function () { chooseSection(s, false); }); });
      $("settingsTabs").addEventListener("keydown", onTabKey);
      // на ноутбуке разделы стоят столбиком, на телефоне — строкой: подсказка чтению с экрана, какими стрелками ходить
      var wide = win.matchMedia ? win.matchMedia("(min-width: 900px)") : null;
      var orient = function () { $("settingsTabs").setAttribute("aria-orientation", wide && wide.matches ? "vertical" : "horizontal"); };
      orient();
      if (wide && wide.addEventListener) wide.addEventListener("change", orient);
      if (win.addEventListener) win.addEventListener("hashchange", function () { var h = sectionFromHash(); if (h) { nav.wanted = h; syncSections(); } });
      syncSections();
    }

    // ----- тема
    function renderThemeSwitch() {
      var host = $("themeHost");
      clear(host);
      Theme.modes.forEach(function (mode) {
        var b = doc.createElement("button");
        b.setAttribute("type", "button"); b.className = "lang-btn lang-btn--cap"; b.textContent = t("theme." + mode);
        b.setAttribute("data-mode", mode); b.setAttribute("aria-pressed", Theme.get() === mode ? "true" : "false");
        b.addEventListener("click", function () { Theme.set(mode); relabel(); renderThemeSwitch(); });
        host.appendChild(b);
      });
    }

    // ----- переключатели страницы «Узнать товар»
    function readSettings() { try { return cleanSettings(JSON.parse(win.localStorage.getItem(SETTINGS_KEY) || "null")); } catch (e) { return cleanSettings(null); } }
    function storeSettings() {
      var cfg = { auto: !!$("autoToggle").checked };
      try { win.localStorage.setItem(SETTINGS_KEY, JSON.stringify(cfg)); } catch (e) { /* без запоминания — начнёт с умолчаний */ }
    }

    // ----- вход: форма или «Вы вошли как …»; меню показывает «Товары» и «Управление» по правам (без входа лишние пункты просто не видны)
    var account = { name: null, known: !auth.getToken() };      // name — кто вошёл (null — никто); known: false — ждём ответ сервера, пока не показываем ни форму, ни имя
    var loginMsg = null;                                         // {key, params} | null — строка ошибки под формой, хранится ключом и перерисовывается при смене языка
    // Временный пароль (документ 05, §12.2–§12.3): после входа им — не сеанс, а пропуск; здесь сотрудник задаёт свой пароль.
    var initialMsg = null;
    function changingPassword() { return !auth.getToken() && !!auth.passwordChange(); }
    function renderInitial() {
      var pass = auth.passwordChange(), on = changingPassword();
      setHidden($("initialPanel"), !on);
      if (!on) return;
      $("initialPrompt").textContent = t("login.password_change_prompt");
      $("initialNewLabel").textContent = t("security.password_new", { min: MIN_PASSWORD });
      setHidden($("initialCodeField"), !(pass && pass.codeRequired));
      var err = $("initialError"), text = initialMsg ? t(initialMsg.key, initialMsg.params) : "";
      err.textContent = text; setHidden(err, !text);
    }
    function setInitial(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var next = $("initialNew").value, again = $("initialRepeat").value, code = $("initialCode").value;
      if (next !== again) { $("initialRepeat").value = ""; initialMsg = { key: "security.password_mismatch" }; renderInitial(); return Promise.resolve(null); }
      $("initialNew").value = ""; $("initialRepeat").value = ""; $("initialCode").value = "";
      var btn = $("initialBtn"); btn.disabled = true;
      return auth.setInitialPassword(next, code).then(function (r) {
        if (!r.ok) { initialMsg = r.params ? { key: r.key, params: r.params } : { key: r.key }; renderAccount(); return null; }
        initialMsg = null;
        if (r.signedIn) return refreshAccount();
        loginMsg = { key: "login.password_set_sign_in", ok: true }; renderAccount();                 // нужен второй фактор — вход с новым паролем
        return null;
      }).then(function (x) { btn.disabled = false; return x; }, function (e) { btn.disabled = false; throw e; });
    }
    function renderAccount() {
      var signedIn = account.name !== null;
      setHidden($("loginPanel"), signedIn || !account.known || changingPassword() || enrolling()); setHidden($("accountInfo"), !signedIn);
      renderInitial();
      if (signedIn) $("accountName").textContent = t("settings.signed_in", { name: account.name });
      var err = $("loginError"), text = loginMsg ? t(loginMsg.key, loginMsg.params) : "";
      err.textContent = text; setHidden(err, !text);
      err.className = loginMsg && loginMsg.ok ? "notice" : "notice notice--danger";      // «пароль установлен» — не ошибка
      err.setAttribute("role", loginMsg && loginMsg.ok ? "status" : "alert");
      renderSecurity(); renderCustomerQr(); renderBackup(); renderGemini();          // после выхода карточка Gemini тоже прячется (раньше оставалась до перезагрузки)
    }
    function revealRail() { /* меню рисует shell.js по правам */ }
    function refreshAccount() {
      return auth.me().then(function (r) {
        account.known = true;
        if (r.status === "ok") {
          var me = r.me || {};
          account.name = String(me.username || "—"); loginMsg = null;
          revealRail(Array.isArray(me.permissions) ? me.permissions : []);
          loadSecurity().catch(report);
          loadPin().catch(report);
          loadCustomerQr().catch(report);
          if (Array.isArray(me.permissions) && me.permissions.indexOf("store:manage") >= 0) { loadBackup().catch(report); loadGemini().catch(report); } else { bkp.data = null; gem.data = null; renderGemini(); }
        } else {
          account.name = null; revealRail([]); resetSecurity(); cqr.data = null; bkp.data = null;
          loginMsg = r.status === "expired" ? { key: "login.expired" } : r.status === "error" ? { key: r.key } : null;
        }
        renderAccount();
        return r;
      });
    }
    // Вход — на единой странице login.html (редизайн 2026-11-15); отсюда — только кнопка «Войти» с возвратом сюда.
    function doLogin(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      auth.goLogin("");
      return Promise.resolve(null);
    }
    // QR-код страницы покупателя (просьба владельца 2026-11-16): какой адрес сейчас в QR и лист для печати — любому сотруднику.
    var cqr = { data: null, msg: null };
    function renderCustomerQr() {
      var d = cqr && cqr.data, shown = account.name !== null && !!d;
      setHidden($("customerQrGroup"), !shown);
      if (!shown) return;
      var hasUrl = !!d.url, img = /^data:image\/svg\+xml;base64,/.test(d.qr || "") ? d.qr : "";
      $("cqrHint").textContent = t(d.source === "internet" ? "cqr.internet" : d.source === "wifi" ? "cqr.wifi" : "cqr.none");
      if (img) $("cqrImg").setAttribute("src", img); else $("cqrImg").removeAttribute("src");
      $("cqrImg").setAttribute("alt", t("cqr.title"));
      setHidden($("cqrImg"), !img);
      $("cqrUrl").textContent = d.url || ""; setHidden($("cqrUrl"), !hasUrl);
      setHidden($("cqrPrintBtn"), !hasUrl);
      var msg = cqr.msg ? t(cqr.msg.key, cqr.msg.params) : "";
      $("cqrMsg").textContent = msg; setHidden($("cqrMsg"), !msg);
    }
    function loadCustomerQr() {
      return api("/api/v1/catalog/customer-qr").then(function (r) {
        cqr.data = r.res.ok && r.data && typeof r.data === "object" ? { url: String(r.data.url || ""), source: String(r.data.source || "none"), qr: String(r.data.qr || "") } : null;
        renderCustomerQr();
      });
    }
    function downloadCustomerQr() {
      cqr.msg = null; renderCustomerQr();
      return win.fetch(auth.apiBase() + "/api/v1/catalog/customer-qr/print.png", { headers: auth.authHeaders() }).then(function (res) {
        if (!res.ok) { cqr.msg = { key: "login.failed", params: { reason: "HTTP " + res.status } }; renderCustomerQr(); return null; }
        return res.blob().then(function (blob) {
          var href = win.URL.createObjectURL(blob), a = doc.createElement("a");
          a.href = href; a.download = "qr-pokupatel.png"; doc.body.appendChild(a); a.click(); doc.body.removeChild(a);
          win.setTimeout(function () { win.URL.revokeObjectURL(href); }, 1000);
          cqr.msg = { key: "cqr.downloaded", params: { file: "qr-pokupatel.png" } }; renderCustomerQr();
          return null;
        });
      }, function () { cqr.msg = { key: "error.network" }; renderCustomerQr(); return null; });
    }
    // Резервная копия магазина (облегчённый режим, app/services/lite_backup.py, 2026-11-16): когда была, куда, «Сделать копию сейчас».
    // Только администратору (право store:manage); в полном режиме (Docker) сервер отвечает available: false — блока нет.
    var bkp = { data: null, msg: null, timer: null, dirMsg: null, dirSynced: false, gMsg: null };
    function renderBackup() {
      var d = bkp.data, shown = account.name !== null && !!d && d.available === true;
      setHidden($("backupGroup"), !shown);
      if (!shown) return;
      $("bkpLast").textContent = d.running ? t("bkp.running") : d.last_ok ? t("bkp.last_ok", { when: when(String(d.last_ok)) }) : t("bkp.never");
      var list = $("bkpPlaces"); clear(list);
      (Array.isArray(d.destinations) ? d.destinations : []).forEach(function (p) {
        var li = doc.createElement("li");
        li.textContent = t(p.kind === "cloud" ? "bkp.place_cloud" : "bkp.place_local", { path: String(p.path || ""), n: Number(p.copies) || 0 });
        list.appendChild(li);
      });
      var g = d.google && typeof d.google === "object" ? d.google : { state: "unavailable" };
      $("bkpNoCloud").textContent = t(g.state === "unavailable" ? "bkp.no_cloud" : "bkp.no_cloud_google");
      setHidden($("bkpNoCloud"), !!d.cloud || g.state === "waiting");
      var err = d.last_error && !d.running ? t("bkp.failed", { error: String(d.last_error) }) : "";
      $("bkpError").textContent = err; setHidden($("bkpError"), !err);
      var msg = bkp.msg ? t(bkp.msg.key, bkp.msg.params) : "";
      $("bkpMsg").textContent = msg; setHidden($("bkpMsg"), !msg);
      $("bkpNowBtn").disabled = !!d.running;
      renderBackupDir(d);
      renderBackupGoogle(g);
    }
    // Своя папка (2026-11-16): браузер не отдаёт путь из «Обзора», поэтому — поле + кнопки дисков с местом от сервера.
    function size(bytes) {
      var n = Number(bytes) || 0;
      return n >= 1073741824 ? t("bkp.size_gb", { n: (n / 1073741824).toFixed(n >= 10737418240 ? 0 : 1) }) : t("bkp.size_mb", { n: Math.max(1, Math.round(n / 1048576)) });
    }
    function renderBackupDir(d) {
      var local = d.local && typeof d.local === "object" ? d.local : {};
      var input = $("bkpDir");
      if (!bkp.dirSynced) { input.value = String(local.chosen || ""); bkp.dirSynced = true; }
      var fb = local.fallback_from ? t("bkp.dir_fallback", { path: String(local.fallback_from) }) : "";
      $("bkpDirFallback").textContent = fb; setHidden($("bkpDirFallback"), !fb);
      var box = $("bkpDrives"); clear(box);
      (Array.isArray(d.drives) ? d.drives : []).forEach(function (drv) {
        var b = doc.createElement("button");
        b.type = "button"; b.className = "chip chip--filter";
        b.textContent = t(drv.removable ? "bkp.drive_removable" : "bkp.drive", { path: String(drv.path || "").replace(/\\$/, ""), free: size(drv.free) });
        b.addEventListener("click", function () { input.value = String(drv.path || ""); bkp.dirMsg = null; renderBackup(); if (input.focus) input.focus(); });
        box.appendChild(b);
      });
      setHidden(box, !box.firstChild);
      $("bkpDirHint").textContent = local.need ? t("bkp.dir_need", { need: size(local.need) }) : "";
      var m = bkp.dirMsg ? t(bkp.dirMsg.key, bkp.dirMsg.params) : "";
      $("bkpDirMsg").textContent = m; setHidden($("bkpDirMsg"), !m);
      $("bkpDirMsg").className = bkp.dirMsg && bkp.dirMsg.bad ? "notice notice--danger" : "notice";
      setHidden($("bkpDirReset"), !local.chosen);
    }
    function saveBackupDir(path) {
      bkp.dirMsg = null; $("bkpDirSave").disabled = true;
      return api("/api/v1/admin/backup/folder", "PUT", { path: path }).then(function (r) {
        $("bkpDirSave").disabled = false;
        if (r.res.ok && r.data) {
          bkp.data = r.data; bkp.dirSynced = false;
          bkp.dirMsg = { key: path ? "bkp.dir_saved" : "bkp.dir_default", params: { path: String((r.data.local || {}).path || "") } };
        } else { var p = problemOf(r); bkp.dirMsg = { key: p.key, params: p.params, bad: true }; }
        renderBackup();
        return null;
      }, function () { $("bkpDirSave").disabled = false; bkp.dirMsg = { key: "error.network", bad: true }; renderBackup(); return null; });
    }
    // Google Диск напрямую (app/services/gdrive_backup.py): вход по коду на google.com/device — с этого компьютера или с телефона.
    function renderBackupGoogle(g) {
      var st = String(g.state || "unavailable");
      setHidden($("bkpGoogle"), st === "unavailable");
      if (st === "unavailable") return;
      var stateText = st === "connected" ? (g.email ? t("bkp.g_connected", { email: String(g.email) }) : t("bkp.g_connected_noemail"))
        : st === "lost" ? t("bkp.g_lost") : st === "waiting" ? t("bkp.g_wait_title") : t("bkp.g_off");
      if (st === "connected" && g.last_ok && !g.running) stateText += " " + t("bkp.g_last_ok", { when: when(String(g.last_ok)) });
      $("bkpGState").textContent = stateText;
      setHidden($("bkpGWait"), st !== "waiting");
      if (st === "waiting") {
        $("bkpGCode").textContent = String(g.user_code || "");
        var url = /^https:\/\//.test(String(g.verification_url || "")) ? String(g.verification_url) : "https://www.google.com/device";
        $("bkpGLink").setAttribute("href", url); $("bkpGLink").textContent = url.replace(/^https:\/\/(www\.)?/, "");
      }
      var pr = g.running && g.progress && Number(g.progress.total) > 0 ? t("bkp.g_progress", { done: Number(g.progress.done) || 0, total: Number(g.progress.total) })
        : g.running ? t("bkp.g_sending") : "";
      $("bkpGProgress").textContent = pr; setHidden($("bkpGProgress"), !pr);
      var err = g.connect_error && st !== "waiting" ? t(g.connect_error === "denied" ? "bkp.g_err_denied" : g.connect_error === "expired" ? "bkp.g_err_expired" : "bkp.g_err_failed")
        : st === "connected" && g.last_error && !g.running ? t("bkp.g_failed", { error: String(g.last_error) }) : "";
      $("bkpGError").textContent = err; setHidden($("bkpGError"), !err);
      var m = bkp.gMsg ? t(bkp.gMsg.key, bkp.gMsg.params) : "";
      $("bkpGMsg").textContent = m; setHidden($("bkpGMsg"), !m);
      setHidden($("bkpGConnect"), !(st === "off" || st === "lost"));
      setHidden($("bkpGCancel"), st !== "waiting");
      setHidden($("bkpGDisconnect"), st !== "connected");
    }
    function googleCall(path, method) {
      bkp.gMsg = null;
      return api(path, method).then(function (r) {
        if (!r.res.ok) { bkp.gMsg = problemOf(r); renderBackup(); return null; }
        return loadBackup();
      }, function () { bkp.gMsg = { key: "error.network" }; renderBackup(); return null; });
    }
    function loadBackup() {
      if (bkp.timer && win.clearTimeout) win.clearTimeout(bkp.timer);
      bkp.timer = null;
      return api("/api/v1/admin/backup").then(function (r) {
        var was = !!(bkp.data && bkp.data.running);
        var wasG = bkp.data && bkp.data.google ? String(bkp.data.google.state) : "";
        bkp.data = r.res.ok && r.data && typeof r.data === "object" ? r.data : null;
        if (was && bkp.data && !bkp.data.running) bkp.msg = bkp.data.last_error ? null : { key: "bkp.done" };
        var g = bkp.data && bkp.data.google ? bkp.data.google : null;
        if (wasG === "waiting" && g && g.state === "connected") bkp.gMsg = { key: "bkp.g_done" };
        renderBackup();
        // пока копия идёт, отправляется в Google Диск или ждём входа в Google — спрашивать раз в 3 секунды
        var busy = bkp.data && (bkp.data.running || (g && (g.running || g.state === "waiting")));
        if (busy && win.setTimeout) bkp.timer = win.setTimeout(function () { loadBackup().catch(report); }, 3000);
      });
    }
    function backupNow() {
      bkp.msg = null; $("bkpNowBtn").disabled = true;
      return api("/api/v1/admin/backup", "POST").then(function (r) {
        if (r.res.status === 409 && r.data && r.data.code === "backup_running") bkp.msg = { key: "bkp.running" };
        else if (!r.res.ok) bkp.msg = problemOf(r);
        else { bkp.msg = { key: "bkp.started" }; if (bkp.data) bkp.data.running = true; }
        renderBackup();
        return r.res.ok ? loadBackup() : null;
      }, function () { bkp.msg = { key: "error.network" }; renderBackup(); return null; });
    }
    // «Глобальный ИИ» Gemini (app/services/gemini.py): ключ вводит сам владелец; сервер его не показывает — только 4 последних знака.
    var gem = { data: null, msg: null };
    function renderGemini() {
      var d = gem.data, shown = account.name !== null && !!d;
      setHidden($("geminiGroup"), !shown);
      if (!shown) return;
      var st = String(d.state || "no_key");
      $("gemState").textContent = d.configured ? t("gem.state_" + (I18N.has("gem.state_" + st) ? st : "failed"), { tail: String(d.key_tail || "") }) : t("gem.state_no_key");
      var usage = d.configured ? t("gem.usage", { n: Number(d.used_today) || 0, limit: Number(d.daily_limit) || 0 }) : "";
      $("gemUsage").textContent = usage; setHidden($("gemUsage"), !usage);
      setHidden($("gemKeyRemove"), !d.configured);
      setHidden($("gemOptions"), !d.configured);
      $("gemEnabled").checked = !!d.enabled;
      $("gemPhotos").checked = !!d.photos;
      $("gemPhotos").disabled = !d.enabled;
      var m = gem.msg ? t(gem.msg.key, gem.msg.params) : "";
      $("gemMsg").textContent = m; setHidden($("gemMsg"), !m);
      $("gemMsg").className = gem.msg && gem.msg.bad ? "notice notice--danger" : "notice";
    }
    function loadGemini() {
      return api("/api/v1/admin/gemini").then(function (r) {
        gem.data = r.res.ok && r.data && typeof r.data === "object" ? r.data : null;
        renderGemini();
      });
    }
    function geminiCall(path, method, body, okKey) {
      gem.msg = null; renderGemini();
      return api(path, method, body).then(function (r) {
        if (!r.res.ok) { var p = problemOf(r); gem.msg = { key: p.key, params: p.params, bad: true }; renderGemini(); return null; }
        gem.data = r.data;
        gem.msg = okKey ? { key: r.data && r.data.checked === false ? "gem.saved_unchecked" : okKey } : null;
        renderGemini();
        return null;
      }, function () { gem.msg = { key: "error.network", bad: true }; renderGemini(); return null; });
    }
    // ПИН-код для входа на этом компьютере (сервер принимает его только отсюда — app/core/local_pin.py).
    var pinState = { shown: false, has: false, msg: null, pwOpen: false, pwMsg: null };
    function renderPin() {
      setHidden($("pinGroup"), !pinState.shown);
      if (!pinState.shown) return;
      $("pinStatus").textContent = t(pinState.has ? "pin.status_on" : "pin.status_off");
      setHidden($("pinCurrentField"), !pinState.has);
      var m = $("pinMsg");
      m.textContent = pinState.msg ? t(pinState.msg.key, pinState.msg.params || {}) : "";
      m.className = pinState.msg && pinState.msg.ok ? "notice" : "notice notice--danger";
      setHidden(m, !pinState.msg);
      // Пароль для входа с других устройств — подтверждается ПИН-кодом (после «Придумайте ПИН» прежний пароль случайный).
      setHidden($("pinPwBox"), !pinState.has);
      setHidden($("pinPwButtons"), pinState.pwOpen);
      setHidden($("pinPwForm"), !pinState.pwOpen);
      $("pinPwNewLabel").textContent = t("security.password_new", { min: MIN_PASSWORD });
      var pm = $("pinPwMsg");
      pm.textContent = pinState.pwMsg ? t(pinState.pwMsg.key, pinState.pwMsg.params || {}) : "";
      pm.className = pinState.pwMsg && pinState.pwMsg.ok ? "notice" : "notice notice--danger";
      setHidden(pm, !pinState.pwMsg);
    }
    function openPinPassword() {
      pinState.pwOpen = true; pinState.pwMsg = null; renderPin();
      var p = $("pinPwPin"); if (p && p.focus) p.focus();
    }
    // Сервер проверяет ПИН, задаёт пароль, завершает все сеансы и выдаёт этому устройству новый — его токен заменяет прежний.
    function savePinPassword(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var pin = String($("pinPwPin").value || "").replace(/\D+/g, ""), next = $("pinPwNew").value, again = $("pinPwRepeat").value;
      $("pinPwPin").value = ""; $("pinPwNew").value = ""; $("pinPwRepeat").value = "";
      if (next !== again) { pinState.pwMsg = { key: "security.password_mismatch" }; renderPin(); return Promise.resolve(null); }
      if (next.length < MIN_PASSWORD) { pinState.pwMsg = { key: "server.password_too_short", params: { min: MIN_PASSWORD } }; renderPin(); return Promise.resolve(null); }
      var btn = $("pinPwSaveBtn"); btn.disabled = true;
      return api("/api/v1/auth/password/by-pin", "POST", { pin: pin, new_password: next }).then(function (r) {
        if (r.res.ok && r.data && typeof r.data.access_token === "string" && r.data.access_token) {
          auth.setToken(r.data.access_token);
          pinState.pwOpen = false; pinState.pwMsg = { key: "pinpw.saved", ok: true };
        } else if (r.res.status === 401) {
          auth.setToken(null); renderPin(); return refreshAccount();
        } else {
          pinState.pwMsg = r.res.status === 429 ? { key: "login.throttled" } : problemOf(r);
        }
        renderPin(); return r;
      }, function () { pinState.pwMsg = { key: "error.network" }; renderPin(); })
        .then(function (x) { btn.disabled = false; return x; }, function (e) { btn.disabled = false; throw e; });
    }
    function loadPin() {
      if (account.name === null || typeof auth.localInfo !== "function") { pinState.shown = false; renderPin(); return Promise.resolve(null); }
      return auth.localInfo().then(function (local) {
        pinState.shown = !!local.this_computer;
        pinState.has = (local.users || []).some(function (u) { return u.username === account.name; });
        renderPin();
        return local;
      });
    }
    function savePin(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var digits = function (id) { return String($(id).value || "").replace(/\D+/g, ""); };
      var next = digits("pinNew"), again = digits("pinRepeat"), current = digits("pinCurrent");
      $("pinNew").value = ""; $("pinRepeat").value = ""; $("pinCurrent").value = "";
      if (next.length !== 6) { pinState.msg = { key: "signin.pin_rule_short" }; renderPin(); return Promise.resolve(null); }
      if (next !== again) { pinState.msg = { key: "signin.mismatch" }; renderPin(); return Promise.resolve(null); }
      var btn = $("pinSaveBtn"); btn.disabled = true;
      return auth.setPin(next, pinState.has ? current : "").then(function (r) {
        pinState.msg = r.ok ? { key: "pin.saved", ok: true } : { key: r.key, params: r.params };
        if (r.ok) pinState.has = true;
        renderPin();
        return r;
      }).then(function (x) { btn.disabled = false; return x; }, function (e) { btn.disabled = false; throw e; });
    }
    function doLogout() {
      var done = auth.logout();                                  // токен стирается сразу, сервер уведомляется по возможности
      account.name = null; account.known = true; loginMsg = null; revealRail([]); resetSecurity(); renderAccount();
      pinState.shown = false; renderPin();
      // Вышли — на страницу входа (как кнопка «Выйти» в меню): на этом компьютере там сразу ПИН-код.
      return done.then(function () { if (win.location && typeof win.location.replace === "function") win.location.replace("login.html"); });
    }

    // ----- безопасность входа: второй фактор и сеансы (документ 18). Только после входа; данные — с сервера, тексты — ключами.
    // enrolling: администратор без второго фактора вошёл паролем и получил пропуск настройки (решение В-3) — сеанса ещё нет,
    // запросы идут с пропуском; recovery: коды восстановления, показанные один раз (в памяти страницы, не в хранилище).
    var security = { mfa: null, sessions: [], step: "idle", msg: null, done: null, secret: null, uri: null, qr: null, recovery: null };
    var MIN_PASSWORD = 8;                                        // как MIN_PASSWORD_LENGTH в app/core/security.py (сервер проверяет сам)
    var LOCALES = { ru: "ru", uz: "uz-Latn", "uz-Cyrl": "uz-Cyrl", en: "en" };
    var KIND_KEYS = { phone: "security.kind_phone", tablet: "security.kind_tablet", computer: "security.kind_computer" };
    var SOURCE_KEYS = { local: "security.source_local", lan: "security.source_lan", remote: "security.source_remote" };
    function resetSecurity() { security = { mfa: null, sessions: [], step: "idle", msg: null, done: null, secret: null, uri: null, qr: null, recovery: null }; renderSecurity(); }
    function enrolling() { return !auth.getToken() && !!auth.enrollToken(); }
    function api(path, method, body) {
      var headers = auth.authHeaders({ enroll: true });
      var init = { method: method || "GET", headers: headers };
      if (body !== undefined) { init.headers["Content-Type"] = "application/json"; init.body = JSON.stringify(body); }
      return win.fetch(auth.apiBase() + path, init).then(function (res) {
        return res.json().then(function (data) { return { res: res, data: data }; }, function () { return { res: res, data: null }; });
      });
    }
    function problemOf(r) {
      var code = r.data && typeof r.data.code === "string" && /^[a-z_]+$/.test(r.data.code) ? r.data.code : null;
      if (code && I18N.has("server." + code)) return { key: "server." + code, params: r.data.params || {} };
      if (r.res.status === 401) return { key: "login.expired" };
      return { key: "login.failed", params: { reason: "HTTP " + r.res.status } };
    }
    function when(iso) {
      if (!iso) return "—";
      var d = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(iso) ? iso : iso + "Z");          // сервер отдаёт время UTC без пояса
      if (isNaN(d.getTime())) return "—";
      try { return new Intl.DateTimeFormat(LOCALES[I18N.getLang()] || "ru", { dateStyle: "medium", timeStyle: "short" }).format(d); }
      catch (e) { return d.toISOString().slice(0, 16).replace("T", " "); }
    }
    function deviceText(s) {
      if (s.device_label) return s.device_label;
      var parts = [t(KIND_KEYS[s.device_kind] || "security.kind_unknown")];
      if (s.device_os) parts.push(s.device_os);
      if (s.device_browser) parts.push(s.device_browser);
      return parts.join(" · ");
    }
    function loadSecurity() {
      if (enrolling()) {
        return api("/api/v1/auth/2fa").then(function (r) {
          if (r.res.status === 401) { auth.setEnrollToken(null); loginMsg = { key: "login.code_expired" }; renderAccount(); return null; }
          if (r.res.ok) security.mfa = r.data || null; else security.msg = problemOf(r);
          renderSecurity(); return null;
        }, function () { security.msg = { key: "error.network" }; renderSecurity(); });
      }
      return Promise.all([api("/api/v1/auth/2fa"), api("/api/v1/auth/sessions")]).then(function (rs) {
        if (rs[0].res.ok) security.mfa = rs[0].data || null; else security.msg = problemOf(rs[0]);
        if (rs[1].res.ok) security.sessions = Array.isArray(rs[1].data) ? rs[1].data : []; else security.msg = problemOf(rs[1]);
        renderSecurity();
      }, function () { security.msg = { key: "error.network" }; renderSecurity(); });
    }
    function renderSecurity() {
      var enroll = enrolling(), on = account.name !== null || enroll;
      setHidden($("securityGroup"), !on);
      setHidden($("sessionsGroup"), !on || enroll);                   // «Где выполнен вход» — отдельная карточка; при настройке второго фактора сеанса ещё нет
      if (!on) return;
      var mfa = security.mfa || {}, idle = security.step === "idle";
      setHidden($("enrollPanel"), !enroll || security.step !== "idle");
      var left = auth.recoveryLeft(), warn = $("recoveryWarning");
      warn.textContent = left !== null && !enroll ? t("security.recovery_login_warning", { n: left }) : ""; setHidden(warn, !warn.textContent);
      setHidden($("mfaRequired"), !mfa.enabled || !mfa.required);
      var leftEl = $("recoveryLeft");
      leftEl.textContent = mfa.enabled && typeof mfa.recovery_left === "number" ? t("security.recovery_left", { n: mfa.recovery_left }) : "";
      setHidden(leftEl, !leftEl.textContent);
      setHidden($("recoveryNewBtn"), !mfa.enabled || !idle || enroll);
      setHidden($("passwordButtons"), !idle || enroll || !security.mfa);
      setHidden($("passwordForm"), security.step !== "password");
      setHidden($("pwCodeField"), !mfa.enabled);
      $("pwNewLabel").textContent = t("security.password_new", { min: MIN_PASSWORD });
      setHidden($("recoveryForm"), security.step !== "recovery");
      var codes = Array.isArray(security.recovery) ? security.recovery : [], list0 = $("recoveryList");
      clear(list0);
      codes.forEach(function (c) { var li = doc.createElement("li"); li.textContent = String(c); list0.appendChild(li); });
      setHidden($("recoveryBox"), !codes.length);
      setHidden($("sessionsTitle"), enroll); setHidden($("sessionList"), enroll); setHidden($("sessionButtons"), enroll);
      $("mfaStatus").textContent = security.mfa && !enroll ? (mfa.enabled ? t("security.mfa_on", { date: when(mfa.enabled_at) }) : t("security.mfa_off")) : "";
      setHidden($("mfaStatus"), !$("mfaStatus").textContent);          // при обязательной настройке «достаточно пароля» — неправда
      setHidden($("mfaUnavailable"), !security.mfa || mfa.enabled || mfa.available !== false);
      setHidden($("mfaEnableBtn"), !security.mfa || mfa.enabled || mfa.available === false || !idle || enroll);
      setHidden($("mfaDisableBtn"), !security.mfa || !mfa.enabled || !idle || !!mfa.required);
      setHidden($("mfaSetupForm"), security.step !== "setup");
      setHidden($("mfaConfirmForm"), security.step !== "confirm");
      setHidden($("mfaDisableForm"), security.step !== "disable");
      $("mfaSecret").textContent = security.step === "confirm" ? (security.secret || "") : "";
      var qr = security.step === "confirm" && /^data:image\/svg\+xml;base64,/.test(security.qr || "") ? security.qr : "";
      if (qr) $("mfaQr").setAttribute("src", qr); else $("mfaQr").removeAttribute("src");
      setHidden($("mfaQr"), !qr); setHidden($("mfaQrHint"), !qr);
      $("mfaLink").setAttribute("href", security.step === "confirm" && /^otpauth:\/\//.test(security.uri || "") ? security.uri : "#");
      var err = $("securityError"), errText = security.msg ? t(security.msg.key, security.msg.params) : "";
      err.textContent = errText; setHidden(err, !errText);
      var done = $("securityDone"), doneText = security.done ? t(security.done.key, security.done.params) : "";
      done.textContent = doneText; setHidden(done, !doneText);
      var list = $("sessionList");
      clear(list);
      security.sessions.forEach(function (s) {
        var li = doc.createElement("li"); li.className = "sess";
        var text = doc.createElement("div"); text.className = "sess__text";
        var name = doc.createElement("b"); name.textContent = deviceText(s); text.appendChild(name);
        var meta = doc.createElement("span"); meta.className = "sess__meta";
        meta.textContent = t(SOURCE_KEYS[s.source] || "security.source_unknown") + " · " +
          t("security.signed_in_at", { time: when(s.created_at) }) + " · " + t("security.active_at", { time: when(s.last_used_at) });
        text.appendChild(meta); li.appendChild(text);
        if (s.current) { var cur = doc.createElement("span"); cur.className = "chip chip--ok"; cur.textContent = t("security.this_session"); li.appendChild(cur); }
        if (s.mfa) { var two = doc.createElement("span"); two.className = "chip chip--notice"; two.textContent = t("security.with_mfa"); li.appendChild(two); }
        var end = doc.createElement("button"); end.className = "btn btn--secondary"; end.setAttribute("type", "button");
        end.setAttribute("data-session", String(s.id)); end.textContent = s.current ? t("settings.sign_out") : t("security.end_session");
        end.addEventListener("click", guard(function () { return endSession(s); }));
        li.appendChild(end); list.appendChild(li);
      });
    }
    function securityStep(step) { security.step = step; security.msg = null; security.done = null; renderSecurity(); }
    function act(promise, onOk) {
      return promise.then(function (r) {
        if (r.res.status === 401 && enrolling()) { auth.setEnrollToken(null); resetSecurity(); loginMsg = { key: "login.code_expired" }; renderAccount(); return null; }
        if (r.res.status === 401) { auth.setToken(null); return refreshAccount(); }
        if (!r.res.ok) { security.msg = problemOf(r); renderSecurity(); return null; }
        security.msg = null; return onOk(r.data || {});
      }, function () { security.msg = { key: "error.network" }; renderSecurity(); });
    }
    function startSetup(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var pass = $("mfaSetupPass").value; $("mfaSetupPass").value = "";
      return act(api("/api/v1/auth/2fa/setup", "POST", { password: pass }), function (data) {
        security.secret = String(data.secret_grouped || data.secret || ""); security.uri = String(data.otpauth_uri || ""); security.qr = String(data.qr || "");
        security.step = "confirm"; renderSecurity();
        var c = $("mfaConfirmCode"); if (c && c.focus) c.focus();
      });
    }
    function confirmSetup(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var code = $("mfaConfirmCode").value; $("mfaConfirmCode").value = "";
      return act(api("/api/v1/auth/2fa/confirm", "POST", { code: code }), function (data) {
        security.step = "idle"; security.secret = security.uri = security.qr = null;
        security.recovery = Array.isArray(data.recovery_codes) ? data.recovery_codes.map(String) : null;
        security.done = { key: "security.mfa_enabled_done", params: { n: Number(data.other_sessions_ended) || 0 } };
        if (typeof data.access_token === "string" && data.access_token) {         // пропуск настройки сменился на обычный сеанс
          auth.setEnrollToken(null); auth.setToken(data.access_token);
          return refreshAccount();
        }
        return loadSecurity();
      });
    }
    function startEnroll() {
      return act(api("/api/v1/auth/2fa/setup", "POST", {}), function (data) {
        security.secret = String(data.secret_grouped || data.secret || ""); security.uri = String(data.otpauth_uri || ""); security.qr = String(data.qr || "");
        security.step = "confirm"; renderSecurity();
        var c = $("mfaConfirmCode"); if (c && c.focus) c.focus();
      });
    }
    function newRecoveryCodes(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var pass = $("recoveryPass").value, code = $("recoveryCode").value;
      $("recoveryPass").value = ""; $("recoveryCode").value = "";
      return act(api("/api/v1/auth/2fa/recovery-codes", "POST", { password: pass, code: code }), function (data) {
        security.step = "idle"; security.recovery = Array.isArray(data.recovery_codes) ? data.recovery_codes.map(String) : null;
        security.done = { key: "security.recovery_new_done" }; auth.setRecoveryLeft(null);
        return loadSecurity();
      });
    }
    // Смена своего пароля (документ 05, §12.11): текущий пароль, новый дважды, код — если включён второй фактор. Сервер завершает
    // все сеансы и выдаёт этому устройству новый — его токен заменяет прежний.
    function changePassword(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var cur = $("pwCurrent").value, next = $("pwNew").value, again = $("pwRepeat").value, code = $("pwCode").value;
      if (next !== again) { $("pwRepeat").value = ""; security.msg = { key: "security.password_mismatch" }; renderSecurity(); return Promise.resolve(null); }
      $("pwCurrent").value = ""; $("pwNew").value = ""; $("pwRepeat").value = ""; $("pwCode").value = "";
      var body = { current_password: cur, new_password: next };
      if (code) body.code = code;
      return act(api("/api/v1/auth/password", "POST", body), function (data) {
        if (typeof data.access_token === "string" && data.access_token) auth.setToken(data.access_token);
        security.step = "idle"; security.done = { key: "security.password_changed_done" };
        return loadSecurity();
      });
    }
    function disableMfa(evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var pass = $("mfaDisablePass").value, code = $("mfaDisableCode").value;
      $("mfaDisablePass").value = ""; $("mfaDisableCode").value = "";
      return act(api("/api/v1/auth/2fa/disable", "POST", { password: pass, code: code }), function () {
        security.step = "idle"; security.done = { key: "security.mfa_disabled_done" };
        return loadSecurity();
      });
    }
    function endSession(s) {
      if (s.current) return doLogout();
      return act(api("/api/v1/auth/sessions/" + encodeURIComponent(s.id), "DELETE"), function () {
        security.done = { key: "security.session_ended" }; return loadSecurity();
      });
    }
    function endOthers() {
      return act(api("/api/v1/auth/sessions/revoke-others", "POST"), function (data) {
        security.done = { key: "security.ended_others", params: { n: Number(data.count) || 0 } }; return loadSecurity();
      });
    }
    function logoutEverywhere() {
      return auth.logoutEverywhere().then(function (r) {
        if (!r.ok) { security.msg = r.status ? { key: "login.failed", params: { reason: "HTTP " + r.status } } : { key: "error.network" }; renderSecurity(); return null; }
        account.name = null; account.known = true; loginMsg = null; revealRail([]); resetSecurity(); renderAccount();
        return null;
      });
    }

    function relabel() {
      var mode = Theme.get(), theme = $("themeBtn");
      clear(theme);
      theme.appendChild(Icons.make(doc, mode === "dark" ? "moon" : "sun", { size: 20 }));
      theme.setAttribute("aria-label", t("theme.label", { mode: t("theme." + mode) }));
      doc.title = t("nav.settings") + " — " + t("app.name");
    }

    Array.prototype.forEach.call(doc.querySelectorAll("[data-icon]"), function (host) { host.appendChild(Icons.make(doc, host.getAttribute("data-icon"), { size: 22 })); });
    I18N.mountSwitcher($("langHost")); I18N.mountSwitcher($("langHost2"));
    I18N.apply();
    $("rail").setAttribute("aria-label", t("nav.menu"));
    var cfg = readSettings();
    $("autoToggle").checked = cfg.auto;
    relabel(); renderThemeSwitch();
    initSections();
    renderAccount();
    I18N.onChange(function () { relabel(); renderThemeSwitch(); renderAccount(); renderSecurity(); renderPin(); renderCustomerQr(); renderBackup(); $("rail").setAttribute("aria-label", t("nav.menu")); });

    $("themeBtn").addEventListener("click", function () { Theme.next(); relabel(); renderThemeSwitch(); });
    $("autoToggle").addEventListener("change", storeSettings);
    $("loginPanel").addEventListener("submit", guard(doLogin));
    $("initialPanel").addEventListener("submit", guard(setInitial));
    $("pinForm").addEventListener("submit", guard(savePin));
    $("pinPwOpenBtn").addEventListener("click", openPinPassword);
    $("pinPwForm").addEventListener("submit", guard(savePinPassword));
    $("logoutBtn").addEventListener("click", guard(doLogout));
    $("cqrPrintBtn").addEventListener("click", guard(downloadCustomerQr));
    $("bkpNowBtn").addEventListener("click", guard(backupNow));
    $("gemKeyForm").addEventListener("submit", guard(function (evt) {
      if (evt && evt.preventDefault) evt.preventDefault();
      var key = String($("gemKey").value || "").trim();
      if (!key) { gem.msg = { key: "gem.key_empty", bad: true }; renderGemini(); return Promise.resolve(null); }
      return geminiCall("/api/v1/admin/gemini/key", "PUT", { key: key }, "gem.saved").then(function (x) { $("gemKey").value = ""; return x; });
    }));
    $("gemKeyRemove").addEventListener("click", guard(function () {
      if (win.confirm && !win.confirm(t("gem.remove_confirm"))) return Promise.resolve(null);
      return geminiCall("/api/v1/admin/gemini/key", "DELETE", undefined, "gem.removed");
    }));
    $("gemEnabled").addEventListener("change", guard(function () { return geminiCall("/api/v1/admin/gemini/options", "PUT", { enabled: !!$("gemEnabled").checked }); }));
    $("gemPhotos").addEventListener("change", guard(function () { return geminiCall("/api/v1/admin/gemini/options", "PUT", { photos: !!$("gemPhotos").checked }); }));
    $("bkpDirForm").addEventListener("submit", guard(function (evt) { if (evt && evt.preventDefault) evt.preventDefault(); return saveBackupDir(String($("bkpDir").value || "").trim()); }));
    $("bkpDirReset").addEventListener("click", guard(function () { $("bkpDir").value = ""; return saveBackupDir(""); }));
    $("bkpGConnect").addEventListener("click", guard(function () { return googleCall("/api/v1/admin/backup/google/connect", "POST"); }));
    $("bkpGCancel").addEventListener("click", guard(function () { return googleCall("/api/v1/admin/backup/google/cancel", "POST"); }));
    $("bkpGDisconnect").addEventListener("click", guard(function () {
      if (win.confirm && !win.confirm(t("bkp.g_disconnect_confirm"))) return Promise.resolve(null);
      return googleCall("/api/v1/admin/backup/google", "DELETE");
    }));
    $("mfaEnableBtn").addEventListener("click", function () { securityStep("setup"); var p = $("mfaSetupPass"); if (p && p.focus) p.focus(); });
    $("mfaDisableBtn").addEventListener("click", function () { securityStep("disable"); var p = $("mfaDisablePass"); if (p && p.focus) p.focus(); });
    $("mfaSetupForm").addEventListener("submit", guard(startSetup));
    $("mfaConfirmForm").addEventListener("submit", guard(confirmSetup));
    $("mfaDisableForm").addEventListener("submit", guard(disableMfa));
    $("endOthersBtn").addEventListener("click", guard(endOthers));
    $("enrollStartBtn").addEventListener("click", guard(startEnroll));
    $("recoveryNewBtn").addEventListener("click", function () { securityStep("recovery"); var p = $("recoveryPass"); if (p && p.focus) p.focus(); });
    $("recoveryForm").addEventListener("submit", guard(newRecoveryCodes));
    $("logoutAllBtn").addEventListener("click", guard(logoutEverywhere));
    // Коды восстановления показаны один раз; после записи их убирают с экрана (общий компьютер магазина), обратно не показать.
    $("recoveryHideBtn").addEventListener("click", function () { security.recovery = null; renderSecurity(); });
    $("passwordChangeBtn").addEventListener("click", function () { securityStep("password"); var p = $("pwCurrent"); if (p && p.focus) p.focus(); });
    $("passwordForm").addEventListener("submit", guard(changePassword));

    function reload() { return refreshAccount().then(function (me) { if (enrolling()) return loadSecurity(); return me; }).catch(report); }
    return { ready: reload(), reload: reload };
  }

  return { start: start, cleanSettings: cleanSettings, SETTINGS_KEY: SETTINGS_KEY };
});
