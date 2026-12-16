-- Миграция 009: финансовое ядро (этап 1 плана docs/AUDIT_PLAN.md)
--
-- 1. installment_payments становится «книгой плана»: кроме обычных платежей в ней теперь лежат первый взнос
--    (kind = 'down_payment') и зачёт возврата (kind = 'return_credit'). Остаток долга везде считается одинаково:
--    сумма плана − всё, что записано в книге плана. Деньги из кассы — только 'down_payment' и 'payment'.
-- 2. installment_schedule — график платежей по месяцам (строится программой, см. App\Services\DebtService).
-- 3. cash_movements — журнал денег: каждое поступление и каждая выдача из кассы с датой операции.
--    Отчёты и сверка кассы строятся по нему.
-- 4. returns хранит сумму возврата, сколько ушло в погашение долга и сколько денег выдано клиенту и как.
--    Возврат больше не переписывает исходную продажу: sales.total_amount/profit_amount и
--    installment_plans.total_amount остаются такими, какими были при продаже.
--
-- Ниже — перенос старых данных: суммы продаж и планов, которые прежний код уменьшал при возврате,
-- восстанавливаются, а прошлые операции записываются в новые журналы.

ALTER TABLE installment_payments
    ADD COLUMN kind ENUM('down_payment','payment','return_credit') NOT NULL DEFAULT 'payment' AFTER plan_id,
    ADD COLUMN return_id INT UNSIGNED NULL AFTER note,
    ADD KEY idx_payments_kind (plan_id, kind);

ALTER TABLE returns
    ADD COLUMN amount        DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER quantity,
    ADD COLUMN profit_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER amount,
    ADD COLUMN debt_credit   DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER profit_amount,
    ADD COLUMN refund_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER debt_credit,
    ADD COLUMN refund_method ENUM('cash','card') NULL AFTER refund_amount,
    ADD KEY idx_returns_date (created_at);

CREATE TABLE installment_schedule (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id      INT UNSIGNED NOT NULL,
    seq          TINYINT UNSIGNED NOT NULL,
    due_date     DATE NOT NULL,
    amount_due   DECIMAL(14,2) NOT NULL,
    amount_paid  DECIMAL(14,2) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_schedule_plan_seq (plan_id, seq),
    KEY idx_schedule_due (due_date),
    CONSTRAINT fk_schedule_plan FOREIGN KEY (plan_id) REFERENCES installment_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE cash_movements (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id    INT UNSIGNED NOT NULL,
    occurred_at  DATETIME NOT NULL,
    -- sale — немедленная оплата чека; down_payment — первый взнос; payment — платёж по долгу;
    -- refund — деньги, выданные клиенту при возврате; adjustment — ручная корректировка кассы.
    kind         ENUM('sale','down_payment','payment','refund','adjustment') NOT NULL,
    method       ENUM('cash','card') NOT NULL DEFAULT 'cash',
    -- Со знаком: поступление в кассу > 0, выдача из кассы < 0.
    amount       DECIMAL(14,2) NOT NULL,
    sale_id      INT UNSIGNED NULL,
    plan_id      INT UNSIGNED NULL,
    payment_id   INT UNSIGNED NULL,
    return_id    INT UNSIGNED NULL,
    user_id      INT UNSIGNED NULL,
    note         VARCHAR(255) NOT NULL DEFAULT '',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cash_branch_date (branch_id, occurred_at),
    KEY idx_cash_sale (sale_id),
    KEY idx_cash_plan (plan_id),
    CONSTRAINT fk_cash_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------------------------------
-- Перенос старых данных
-- ---------------------------------------------------------------------------------------------------

-- Сумма и прибыль каждого прошлого возврата (раньше не хранились — считались по цене строки чека).
UPDATE returns r
JOIN sale_items si ON si.id = r.sale_item_id
SET r.amount = r.quantity * si.unit_price,
    r.profit_amount = r.quantity * (si.unit_price - si.unit_cost);

-- Прежний код при возврате «долговой» позиции уменьшал сумму плана. Возвращаем исходную сумму,
-- а уменьшение долга записываем зачётом возврата в книгу плана (ниже).
UPDATE installment_plans ip
JOIN (
    SELECT si.sale_id, SUM(r.amount) AS v
    FROM returns r JOIN sale_items si ON si.id = r.sale_item_id
    WHERE si.payment_method = 'installment'
    GROUP BY si.sale_id
) x ON x.sale_id = ip.sale_id
SET ip.total_amount = ip.total_amount + x.v;

-- Сумма и прибыль чека — снова как при продаже (из строк чека, они при возврате не менялись).
UPDATE sales s
JOIN (
    SELECT sale_id, SUM(line_total) AS t, SUM((unit_price - unit_cost) * quantity) AS p
    FROM sale_items GROUP BY sale_id
) x ON x.sale_id = s.id
SET s.total_amount = x.t, s.profit_amount = x.p;

-- Первый взнос — обычная строка книги плана (дата и кассир — как у продажи).
INSERT INTO installment_payments (plan_id, kind, amount, payment_method, paid_at, received_by, note)
SELECT ip.id, 'down_payment', ip.down_payment, s.cash_payment_method, ip.created_at, s.user_id, ''
FROM installment_plans ip
JOIN sales s ON s.id = ip.sale_id
WHERE ip.down_payment > 0;

-- Прошлые возвраты «долговых» позиций — зачётом в книгу плана.
INSERT INTO installment_payments (plan_id, kind, amount, payment_method, paid_at, received_by, note, return_id)
SELECT ip.id, 'return_credit', r.amount, 'cash', r.created_at, r.user_id, '', r.id
FROM returns r
JOIN sale_items si ON si.id = r.sale_item_id
JOIN installment_plans ip ON ip.sale_id = si.sale_id
WHERE si.payment_method = 'installment' AND r.amount > 0;

UPDATE returns r
JOIN sale_items si ON si.id = r.sale_item_id
SET r.debt_credit = r.amount
WHERE si.payment_method = 'installment';

-- Прошлые возвраты позиций, оплаченных сразу: деньги клиенту отдавались тем же способом, что и при покупке.
UPDATE returns r
JOIN sale_items si ON si.id = r.sale_item_id
JOIN sales s ON s.id = si.sale_id
SET r.refund_amount = r.amount, r.refund_method = s.cash_payment_method
WHERE si.payment_method = 'cash';

-- Журнал денег за прошлое.
-- Немедленная часть чека = весь чек − то, что ушло в долг (первый взнос — отдельной строкой ниже).
INSERT INTO cash_movements (branch_id, occurred_at, kind, method, amount, sale_id, user_id)
SELECT s.branch_id, s.created_at, 'sale', s.cash_payment_method,
       s.total_amount - COALESCE(ip.total_amount, 0), s.id, s.user_id
FROM sales s
LEFT JOIN installment_plans ip ON ip.sale_id = s.id
WHERE s.total_amount - COALESCE(ip.total_amount, 0) > 0;

INSERT INTO cash_movements (branch_id, occurred_at, kind, method, amount, sale_id, plan_id, payment_id, user_id, note)
SELECT s.branch_id, p.paid_at, p.kind, p.payment_method, p.amount, s.id, ip.id, p.id, p.received_by, p.note
FROM installment_payments p
JOIN installment_plans ip ON ip.id = p.plan_id
JOIN sales s ON s.id = ip.sale_id
WHERE p.kind IN ('down_payment', 'payment');

INSERT INTO cash_movements (branch_id, occurred_at, kind, method, amount, sale_id, return_id, user_id)
SELECT s.branch_id, r.created_at, 'refund', r.refund_method, -r.refund_amount, s.id, r.id, r.user_id
FROM returns r
JOIN sale_items si ON si.id = r.sale_item_id
JOIN sales s ON s.id = si.sale_id
WHERE r.refund_amount > 0;

-- График платежей для существующих планов строит программа сразу после миграций
-- (scripts/migrate.php → DebtService::ensureSchedules): равными частями от даты начала,
-- последний платёж забирает остаток округления, уже уплаченное гасит первые платежи.
