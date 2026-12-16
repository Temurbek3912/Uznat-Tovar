-- Этап 7.7: «Склад: два остатка и перемещение» (макет docs/mockups/stage7, экран 14).
-- Раньше склад был флагом на весь товар (products.location = shop/warehouse): нельзя было держать 3 шт. в магазине
-- и 6 на складе. Теперь у товара два остатка.
--
-- Как хранится (решение 7.7, минимальный риск для денег и остатков):
--   products.qty_in_stock — по-прежнему ОБЩИЙ остаток (магазин + склад): стоимость остатков, отчёты, бот, приход
--                           «было / станет» и все прежние проверки считают его, как раньше;
--   product_stock          — сколько из общего лежит НЕ в магазине (сейчас одно место — 'warehouse');
--   в магазине             = qty_in_stock − склад (у товара без строки склада всё в магазине — как было).
-- Продажа и возврат меняют только магазин (то есть qty_in_stock, склад не трогают); продать можно не больше,
-- чем в магазине. variant_id = 0 — «без варианта» (варианты товара — пункт 7.17; 0, а не NULL, чтобы работал
-- уникальный ключ). Несколько складов — потом, если владелец скажет (тогда таблица locations вместо ENUM).
CREATE TABLE IF NOT EXISTS product_stock (
    product_id  INT UNSIGNED NOT NULL,
    variant_id  INT UNSIGNED NOT NULL DEFAULT 0,
    location    ENUM('warehouse') NOT NULL DEFAULT 'warehouse',
    qty         INT          NOT NULL DEFAULT 0,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id, variant_id, location),
    CONSTRAINT fk_product_stock_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Журнал перемещений: кто, когда, что, сколько, откуда → куда. batch_id — одно нажатие «Переместить»
-- (id первой строки пачки), чтобы «Последние перемещения» показывали пачку одной строкой.
CREATE TABLE IF NOT EXISTS stock_moves (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_id    INT UNSIGNED NULL,
    branch_id   INT UNSIGNED NOT NULL,
    product_id  INT UNSIGNED NOT NULL,
    variant_id  INT UNSIGNED NOT NULL DEFAULT 0,
    from_loc    ENUM('shop','warehouse') NOT NULL,
    to_loc      ENUM('shop','warehouse') NOT NULL,
    qty         INT          NOT NULL,
    user_id     INT UNSIGNED NULL,
    note        VARCHAR(255) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_stock_moves_branch (branch_id, id),
    KEY idx_stock_moves_batch (batch_id),
    KEY idx_stock_moves_product (product_id),
    CONSTRAINT fk_stock_moves_branch  FOREIGN KEY (branch_id)  REFERENCES branches (id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_moves_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
    CONSTRAINT fk_stock_moves_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Приход можно провести «в магазин» или «на склад».
ALTER TABLE stock_receipts ADD COLUMN location ENUM('shop','warehouse') NOT NULL DEFAULT 'shop' AFTER supplier;

-- Перенос: товар, который был «дома / на складе», — весь его остаток теперь строка склада (магазин = 0).
-- Сумма по местам = прежний qty_in_stock. Колонку products.location оставляем до 7.16 (для отката), но больше не читаем.
INSERT INTO product_stock (product_id, variant_id, location, qty)
SELECT id, 0, 'warehouse', qty_in_stock FROM products WHERE location = 'warehouse' AND qty_in_stock > 0;
