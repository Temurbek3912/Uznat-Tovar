-- Этап 7.6: «Товары, категории, приход» (макеты docs/mockups/stage7, экраны 5–7).
-- Категория: цвет (один из 7 цветов разделов), значок или фото, «быстрая кнопка в Продать» (по умолчанию да —
-- как было: на «Продать» показывались все категории, где есть товар).
ALTER TABLE categories
    ADD COLUMN color VARCHAR(16)  NOT NULL DEFAULT 'goods' AFTER name,
    ADD COLUMN icon  VARCHAR(16)  NULL AFTER color,
    ADD COLUMN photo VARCHAR(255) NULL AFTER icon,
    ADD COLUMN quick TINYINT(1)   NOT NULL DEFAULT 1 AFTER photo;

-- Уже созданным категориям — разные цвета по кругу и значок по названию (ru/uz), остальным — «ярлык».
UPDATE categories SET color = ELT(1 + MOD(id - 1, 7), 'reports', 'cash', 'sell', 'goods', 'clients', 'codes', 'bad');
UPDATE categories SET icon = CASE
    WHEN LOWER(name) LIKE '%плат%' OR LOWER(name) LIKE '%ko''ylak%' OR LOWER(name) LIKE '%koylak%' THEN 'dress'
    WHEN LOWER(name) LIKE '%брюк%' OR LOWER(name) LIKE '%джинс%' OR LOWER(name) LIKE '%shim%' THEN 'jeans'
    WHEN LOWER(name) LIKE '%обув%' OR LOWER(name) LIKE '%poyabzal%' THEN 'shoe'
    WHEN LOWER(name) LIKE '%верхн%' OR LOWER(name) LIKE '%куртк%' OR LOWER(name) LIKE '%kurtka%' THEN 'jacket'
    WHEN LOWER(name) LIKE '%сумк%' OR LOWER(name) LIKE '%sumka%' THEN 'bag'
    WHEN LOWER(name) LIKE '%рубаш%' OR LOWER(name) LIKE '%блуз%' OR LOWER(name) LIKE '%futbol%' THEN 'shirt'
    WHEN LOWER(name) LIKE '%аксесс%' OR LOWER(name) LIKE '%aksess%' THEN 'gem'
    ELSE 'tag' END
WHERE icon IS NULL;

-- Размеры товара — пока справочно, одной строкой «S, M, L» (решение 7.6: учёт остатка по размерам — отдельный пункт
-- 7.17 «Варианты товара»; остаток, продажа и возврат по-прежнему считают товар целиком).
ALTER TABLE products ADD COLUMN sizes VARCHAR(120) NULL AFTER model;

-- Журнал приходов: кто, когда, от какого поставщика, что и сколько пришло (было → стало), закупка за штуку.
-- Остаток меняется как раньше (products.qty_in_stock += пришло) — журнал только записывает, что произошло.
CREATE TABLE IF NOT EXISTS stock_receipts (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id   INT UNSIGNED  NOT NULL,
    user_id     INT UNSIGNED  NULL,
    supplier    VARCHAR(120)  NULL,
    total_qty   INT           NOT NULL DEFAULT 0,
    total_cost  DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_stock_receipts_branch (branch_id, created_at),
    CONSTRAINT fk_stock_receipts_branch FOREIGN KEY (branch_id) REFERENCES branches (id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_receipts_user   FOREIGN KEY (user_id)   REFERENCES users (id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_receipt_items (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    receipt_id  INT UNSIGNED  NOT NULL,
    product_id  INT UNSIGNED  NOT NULL,
    qty         INT           NOT NULL,
    qty_before  INT           NOT NULL,
    unit_cost   DECIMAL(14,2) NULL,
    KEY idx_stock_receipt_items_product (product_id),
    CONSTRAINT fk_stock_receipt_items_receipt FOREIGN KEY (receipt_id) REFERENCES stock_receipts (id) ON DELETE CASCADE,
    CONSTRAINT fk_stock_receipt_items_product FOREIGN KEY (product_id) REFERENCES products (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
