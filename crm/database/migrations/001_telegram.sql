-- Миграция 001: Telegram-уведомления
-- Нужна ТОЛЬКО если вы уже импортировали database/schema.sql раньше.
-- Если разворачиваете базу с нуля — просто используйте schema.sql,
-- он уже содержит эти изменения, выполнять миграцию отдельно не нужно.
--
-- Если при выполнении ALTER TABLE появится ошибка "Duplicate column name" —
-- это нормально, значит колонка уже есть, просто пропустите эту команду.

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key    VARCHAR(100) PRIMARY KEY,
    setting_value  TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE clients ADD COLUMN telegram_chat_id VARCHAR(32) NULL AFTER photo;
