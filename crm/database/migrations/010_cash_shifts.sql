-- Этап 4.1: кассовые смены и Z-отчёт.
--
-- 1. cash_shifts — смена кассы филиала: кто и когда открыл, сколько наличных было в ящике на начало,
--    кто и когда закрыл, сколько насчитали, сколько должно было быть и разница. Касса одна на филиал
--    (решение владельца), поэтому открытая смена тоже одна на филиал — это проверяет ShiftService
--    под блокировкой строки филиала.
-- 2. cash_movements.shift_id — к какой смене относится движение (NULL — смена не была открыта).
--    Новые виды: cash_in (внесение — размен и т. п.) и cash_out (выдача — расход, инкассация);
--    reason — код причины для них.
-- 3. installment_payments.kind = 'payout' — выдача клиенту старой переплаты по плану (сумма со знаком
--    минус): книга плана снова сходится с суммой плана, а деньги уходят из кассы строкой 'refund'.

CREATE TABLE cash_shifts (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id      INT UNSIGNED NOT NULL,
    opened_by      INT UNSIGNED NULL,
    opened_at      DATETIME NOT NULL,
    opening_cash   DECIMAL(14,2) NOT NULL DEFAULT 0,
    closed_by      INT UNSIGNED NULL,
    closed_at      DATETIME NULL,
    -- Заполняются при закрытии: ожидалось = на начало + все наличные движения смены.
    expected_cash  DECIMAL(14,2) NULL,
    counted_cash   DECIMAL(14,2) NULL,
    difference     DECIMAL(14,2) NULL,
    card_total     DECIMAL(14,2) NULL,
    note           VARCHAR(255) NOT NULL DEFAULT '',
    KEY idx_shift_branch (branch_id, closed_at),
    KEY idx_shift_opened (branch_id, opened_at),
    CONSTRAINT fk_shift_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT,
    CONSTRAINT fk_shift_opened FOREIGN KEY (opened_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_shift_closed FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE cash_movements
    ADD COLUMN shift_id INT UNSIGNED NULL AFTER branch_id,
    ADD COLUMN reason VARCHAR(20) NULL AFTER note,
    MODIFY kind ENUM('sale','down_payment','payment','refund','adjustment','cash_in','cash_out') NOT NULL,
    ADD KEY idx_cash_shift (shift_id);

ALTER TABLE installment_payments
    MODIFY kind ENUM('down_payment','payment','return_credit','payout') NOT NULL DEFAULT 'payment';
