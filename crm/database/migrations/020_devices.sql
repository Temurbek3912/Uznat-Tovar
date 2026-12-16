-- Этап 7.14: телефоны и компьютеры, которым владелец разрешил открывать программу по сети магазина.
-- Сам ключ хранится только в cookie устройства, здесь — его sha256. Пока владелец не нажал «Разрешить», у устройства
-- временный ключ ожидания (claimed = 0): он ничего не открывает и после разрешения один раз меняется на постоянный.
-- В копию данных таблица не входит: старая копия не должна возвращать доступ отключённому устройству.
CREATE TABLE devices (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(80)  NOT NULL DEFAULT '',
    kind         ENUM('phone','computer') NOT NULL DEFAULT 'phone',
    status       ENUM('pending','allowed','blocked') NOT NULL DEFAULT 'pending',
    key_hash     CHAR(64)     NOT NULL,
    claimed      TINYINT(1)   NOT NULL DEFAULT 0,
    code         CHAR(4)      NOT NULL DEFAULT '',
    ip_address   VARCHAR(45)  NOT NULL DEFAULT '',
    requested_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at   DATETIME     NULL,
    last_seen_at DATETIME     NULL,
    UNIQUE KEY uq_devices_key (key_hash),
    KEY idx_devices_status (status, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
