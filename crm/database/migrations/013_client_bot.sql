-- Этап 4.4: клиентский бот, напоминания по графику, массовые напоминания и рассылки.
--
-- 1. notifications_log.kind — вид сообщения: напоминания (due_tomorrow, due_today, overdue, manual_reminder)
--    ограничиваются «не чаще раза в сутки» только между собой, а подтверждения платежа и покупки им не мешают.
--    Статус 'queued' — очередь: массовые сообщения отправляет фоновый процесс бота понемногу (лимиты Telegram).
-- 2. clients.news_opt_out — клиент отписался от рассылок о поступлениях и акциях (кнопка в боте).
-- 3. broadcasts — рассылки «новое поступление» / «акция»: текст (только слова, без товаров), кто и когда,
--    сколько получателей. По ней же проверяется лимит частоты.
ALTER TABLE notifications_log
    ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT 'message' AFTER channel,
    ADD COLUMN broadcast_id INT UNSIGNED NULL AFTER kind,
    ADD KEY idx_notif_kind (client_id, kind, created_at),
    ADD KEY idx_notif_status (status, id);

ALTER TABLE clients
    ADD COLUMN news_opt_out TINYINT(1) NOT NULL DEFAULT 0 AFTER telegram_key;

CREATE TABLE broadcasts (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id    INT UNSIGNED NOT NULL,
    kind         ENUM('arrival','promo') NOT NULL,
    text_ru      TEXT NOT NULL,
    text_uz      TEXT NOT NULL,
    recipients   INT UNSIGNED NOT NULL DEFAULT 0,
    created_by   INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_broadcast_branch (branch_id, created_at),
    CONSTRAINT fk_broadcast_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT,
    CONSTRAINT fk_broadcast_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
