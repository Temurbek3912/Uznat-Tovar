-- Миграция 004: фото товаров + смешанная оплата в одном чеке
-- Нужна ТОЛЬКО если уже импортировали schema.sql раньше.
-- Если ошибка "Duplicate column name" — колонка уже есть, пропустите.

ALTER TABLE products ADD COLUMN photo VARCHAR(255) NULL AFTER location;

ALTER TABLE sale_items
    ADD COLUMN payment_method ENUM('cash','installment') NOT NULL DEFAULT 'cash' AFTER line_total;

-- MySQL/MariaDB не дают просто добавить значение в ENUM без пересоздания
-- колонки — вот так это делается безопасно (данные не теряются):
ALTER TABLE sales MODIFY COLUMN sale_type ENUM('cash','installment','mixed') NOT NULL DEFAULT 'cash';
