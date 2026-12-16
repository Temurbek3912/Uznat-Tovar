-- Этап 7.17: «Варианты товара: остаток по каждому размеру».
--
-- В 7.6 размеры были только подсказкой: строка products.sizes («S, M»), а остаток считался по товару целиком
-- (S·2 + M·3 = один товар с остатком 5). Владелец подтвердил 04.12.2026, что нужен остаток по каждому размеру,
-- поэтому появляется таблица вариантов.
--
-- Как хранится (то же правило, что в 7.7, — минимальный риск для денег и остатков):
--   products.qty_in_stock   — по-прежнему ОБЩИЙ остаток товара (все размеры, магазин + склад): отчёты, стоимость
--                             остатков, бот, приход «было / станет» и все прежние проверки считают его, как раньше;
--   product_variants.qty    — сколько из общего приходится на этот размер.
--   Правило: у товара с размерами СУММА qty вариантов = products.qty_in_stock. Продажа, возврат и приход меняют
--   оба числа в одной транзакции под SELECT … FOR UPDATE, поэтому они не разъезжаются.
--   Склад (7.7) остаётся по товару целиком: продать размер можно, если есть и сам размер, и столько в магазине.
--   Остаток размера ПО МЕСТАМ (сколько именно этого размера на складе) не ведётся — для этого в product_stock
--   уже есть variant_id, но экран «Склад» и перемещение по размерам — отдельная работа.
--
-- Перенос старых данных: НИЧЕГО не переносится. У нынешних товаров вариантов нет — они остаются такими же
-- (остаток по товару целиком, products.sizes — та же подсказка). Размеры с остатком появляются только у тех
-- товаров, которым их задали после этой миграции.
CREATE TABLE IF NOT EXISTS product_variants (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id  INT UNSIGNED NOT NULL,
    name        VARCHAR(16)  NOT NULL,
    barcode     VARCHAR(50)  NULL,
    qty         INT          NOT NULL DEFAULT 0,
    sort        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_product_variants_barcode (barcode),
    UNIQUE KEY uq_product_variants_name (product_id, name),
    KEY idx_product_variants_product (product_id, sort, id),
    CONSTRAINT fk_product_variants_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Какой размер продали (NULL — товар без размеров, как все нынешние чеки). Возврат по строке чека возвращает
-- штуки в тот же вариант. ON DELETE SET NULL: если размер потом убрали, чек и возврат остаются целыми.
ALTER TABLE sale_items
    ADD COLUMN variant_id INT UNSIGNED NULL AFTER product_id,
    ADD KEY idx_sale_items_variant (variant_id),
    ADD CONSTRAINT fk_sale_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants (id) ON DELETE SET NULL;

-- Приход — строка на размер (в журнале прихода видно, какого размера сколько пришло).
ALTER TABLE stock_receipt_items
    ADD COLUMN variant_id INT UNSIGNED NULL AFTER product_id,
    ADD KEY idx_stock_receipt_items_variant (variant_id),
    ADD CONSTRAINT fk_stock_receipt_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants (id) ON DELETE SET NULL;
