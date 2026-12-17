-- Этап 7.8: права сотрудников выдаёт владелец (решение владельца 20.11.2026, макет 15).
-- Роль (cashier / manager) — готовый набор прав по умолчанию (App\Core\Permissions::GRANTABLE); здесь только отличия
-- конкретного сотрудника от набора: allowed = 1 — выдано сверх набора, 0 — отобрано из набора. Нет строки — как у роли.
-- Права «только владелец» сюда не пишутся, а если записаны вручную — не действуют (Permissions::allows).
CREATE TABLE IF NOT EXISTS user_permissions (
    user_id    INT UNSIGNED NOT NULL,
    ability    VARCHAR(64)  NOT NULL,
    allowed    TINYINT(1)   NOT NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, ability),
    CONSTRAINT fk_user_permissions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
