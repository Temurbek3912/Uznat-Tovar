-- Миграция 005: учёт оплаты картой (пластиком)
-- Нужна ТОЛЬКО если уже импортировали schema.sql раньше.
-- Если ошибка "Duplicate column name" — колонка уже есть, пропустите.

ALTER TABLE sales ADD COLUMN cash_payment_method ENUM('cash','card') NOT NULL DEFAULT 'cash' AFTER profit_amount;

ALTER TABLE installment_payments ADD COLUMN payment_method ENUM('cash','card') NOT NULL DEFAULT 'cash' AFTER amount;
