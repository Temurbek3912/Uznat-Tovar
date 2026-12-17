-- Миграция 003: отдельный Telegram-бот для персонала/владельца
-- Нужна ТОЛЬКО если уже импортировали schema.sql раньше.
-- Если ошибка "Duplicate column name" — колонка уже есть, пропустите.

ALTER TABLE users ADD COLUMN telegram_chat_id VARCHAR(32) NULL AFTER locked_until;

ALTER TABLE notifications_log
    ADD COLUMN audience ENUM('client','staff') NOT NULL DEFAULT 'client' AFTER client_id;
