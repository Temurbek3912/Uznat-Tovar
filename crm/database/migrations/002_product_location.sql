-- Миграция 002: местоположение товара (магазин/дом-склад)
-- Нужна ТОЛЬКО если уже импортировали schema.sql раньше.
-- Если ошибка "Duplicate column name" — колонка уже есть, пропустите.

ALTER TABLE products
    ADD COLUMN location ENUM('shop','warehouse') NOT NULL DEFAULT 'shop' AFTER min_stock_alert;
