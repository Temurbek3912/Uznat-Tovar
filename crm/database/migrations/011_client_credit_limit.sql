-- Этап 4.2: лимит долга клиента. NULL — действует общий лимит из настроек (app_settings.credit_limit_default),
-- 0 — у этого клиента лимита нет, даже если общий задан. Рейтинг надёжности нигде не хранится — его
-- считает App\Services\ClientRisk по графику платежей.
ALTER TABLE clients
    ADD COLUMN credit_limit DECIMAL(14,2) NULL AFTER language;
