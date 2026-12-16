-- Этап 7.13: PIN сотрудника (4–6 цифр) для быстрого входа на компьютере магазина.
-- pin_hash — bcrypt, NULL = PIN нет (у владельца всегда NULL). Ошибки PIN считаются отдельно от ошибок пароля:
-- 5 подряд — пауза 5 минут (pin_locked_until), 20 без верного входа — только пароль (App\Core\StaffLogin).
ALTER TABLE users
    ADD COLUMN pin_hash         VARCHAR(255)     NULL AFTER password_hash,
    ADD COLUMN pin_failed       TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER locked_until,
    ADD COLUMN pin_locked_until DATETIME         NULL AFTER pin_failed;
