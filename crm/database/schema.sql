-- =====================================================================
-- ShopBase — схема базы данных
-- MySQL 8.0+ / MariaDB 10.4+
-- Кодировка: utf8mb4 (полная поддержка кириллицы, латиницы, эмодзи)
-- Движок: InnoDB (обязателен для внешних ключей и транзакций)
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Филиалы / магазины
-- Раньше каждый филиал = отдельная копия всего сайта. Теперь это просто
-- строка в таблице, и один и тот же код обслуживает все филиалы.
-- ---------------------------------------------------------------------
CREATE TABLE branches (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(150)  NOT NULL,
    city          VARCHAR(100)  NOT NULL DEFAULT '',
    address       VARCHAR(255)  NOT NULL DEFAULT '',
    phone         VARCHAR(30)   NOT NULL DEFAULT '',
    is_active     TINYINT(1)    NOT NULL DEFAULT 1,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Настройки приложения (ключ-значение) — для токена Telegram-бота и т.п.
-- Хранится в БД, а не в config.php, чтобы владелец магазина мог заполнить
-- это через интерфейс, не трогая файлы на сервере.
-- ---------------------------------------------------------------------
CREATE TABLE app_settings (
    setting_key    VARCHAR(100) PRIMARY KEY,
    setting_value  TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Пользователи системы (сотрудники)
-- Пароли — только хеш (password_hash), никогда не в открытом виде.
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id       INT UNSIGNED NOT NULL,
    full_name       VARCHAR(150) NOT NULL,
    -- Логин для входа в систему — обычное имя пользователя (не номер
    -- телефона и не PIN-код), придумывается один раз при создании
    -- сотрудника. Телефон ниже — это просто контактный номер, для входа
    -- он больше не используется.
    username        VARCHAR(50)  NOT NULL,
    phone           VARCHAR(30)  NOT NULL DEFAULT '',
    password_hash   VARCHAR(255) NOT NULL,
    role            ENUM('owner','manager','cashier') NOT NULL DEFAULT 'cashier',
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at   DATETIME     NULL,
    failed_logins   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until    DATETIME     NULL,
    -- Отдельный бот для персонала (не тот же, что у клиентов) — каждый
    -- сотрудник подключает сам себя через "Настройки" в один клик.
    telegram_chat_id VARCHAR(32) NULL,
    -- Язык сообщений бота для персонала ЛИЧНО этому сотруднику ('ru'/'uz').
    -- NULL = сотрудник не выбирал — тогда берётся язык по умолчанию магазина
    -- (Настройки → Уведомления, ключ app_settings.telegram_staff_bot_lang).
    language        VARCHAR(5)   NULL DEFAULT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    KEY idx_users_branch (branch_id),
    CONSTRAINT fk_users_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Клиенты
-- ---------------------------------------------------------------------
CREATE TABLE clients (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id         INT UNSIGNED NOT NULL,
    full_name         VARCHAR(150) NOT NULL,
    phone1            VARCHAR(30)  NOT NULL DEFAULT '',
    phone2            VARCHAR(30)  NOT NULL DEFAULT '',
    passport_series   VARCHAR(5)   NOT NULL DEFAULT '',
    passport_number   VARCHAR(20)  NOT NULL DEFAULT '',
    address           VARCHAR(255) NOT NULL DEFAULT '',
    note              TEXT         NULL,
    photo             VARCHAR(255) NULL,
    telegram_chat_id  VARCHAR(32)  NULL,
    language          VARCHAR(5)   NOT NULL DEFAULT 'ru',
    created_by        INT UNSIGNED NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_clients_branch (branch_id),
    KEY idx_clients_name (full_name),
    KEY idx_clients_phone (phone1),
    CONSTRAINT fk_clients_branch  FOREIGN KEY (branch_id)  REFERENCES branches(id) ON DELETE RESTRICT,
    CONSTRAINT fk_clients_creator FOREIGN KEY (created_by) REFERENCES users(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Категории товаров (заменяет старую tovar_sec)
-- ---------------------------------------------------------------------
CREATE TABLE categories (
    id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name   VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Товары / склад
-- ---------------------------------------------------------------------
CREATE TABLE products (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id        INT UNSIGNED NOT NULL,
    category_id      INT UNSIGNED NULL,
    barcode          VARCHAR(50)  NULL,
    model             VARCHAR(150) NOT NULL DEFAULT '',
    purchase_price   DECIMAL(14,2) NOT NULL DEFAULT 0,
    sale_price       DECIMAL(14,2) NOT NULL DEFAULT 0,
    qty_in_stock     INT NOT NULL DEFAULT 0,
    min_stock_alert  INT NOT NULL DEFAULT 2,
    -- Из оригинального проекта: товар может физически лежать дома/на складе
    -- (ещё не выставлен) или быть в магазине (доступен для продажи).
    -- Продать можно только то, что 'shop' — как и было в старой программе.
    location         ENUM('shop','warehouse') NOT NULL DEFAULT 'shop',
    photo            VARCHAR(255) NULL,
    is_active        TINYINT(1) NOT NULL DEFAULT 1,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_products_barcode (barcode),
    KEY idx_products_branch (branch_id),
    KEY idx_products_category (category_id),
    CONSTRAINT fk_products_branch   FOREIGN KEY (branch_id)   REFERENCES branches(id)   ON DELETE RESTRICT,
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Продажи (шапка чека)
-- ---------------------------------------------------------------------
CREATE TABLE sales (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_id        INT UNSIGNED NOT NULL,
    client_id        INT UNSIGNED NULL,
    user_id          INT UNSIGNED NOT NULL,
    receipt_number   VARCHAR(30)  NOT NULL,
    sale_type        ENUM('cash','installment','mixed') NOT NULL DEFAULT 'cash',
    total_amount     DECIMAL(14,2) NOT NULL DEFAULT 0,
    profit_amount    DECIMAL(14,2) NOT NULL DEFAULT 0,
    -- Как получена немедленная часть оплаты (не то, что ушло в долг) —
    -- наличными в руки или картой через терминал. Для чистой продажи в
    -- рассрочку сюда попадает способ оплаты первого взноса, если он был.
    cash_payment_method ENUM('cash','card') NOT NULL DEFAULT 'cash',
    status           ENUM('completed','returned','partially_returned') NOT NULL DEFAULT 'completed',
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sales_receipt (receipt_number),
    KEY idx_sales_branch_date (branch_id, created_at),
    KEY idx_sales_client (client_id),
    CONSTRAINT fk_sales_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT,
    CONSTRAINT fk_sales_client FOREIGN KEY (client_id) REFERENCES clients(id)  ON DELETE SET NULL,
    CONSTRAINT fk_sales_user   FOREIGN KEY (user_id)   REFERENCES users(id)    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Строки продажи (какие товары входили в чек)
-- ---------------------------------------------------------------------
CREATE TABLE sale_items (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sale_id       INT UNSIGNED NOT NULL,
    product_id    INT UNSIGNED NOT NULL,
    quantity      INT NOT NULL DEFAULT 1,
    unit_price    DECIMAL(14,2) NOT NULL,
    unit_cost     DECIMAL(14,2) NOT NULL,
    line_total    DECIMAL(14,2) NOT NULL,
    -- Один чек может быть смешанным: часть товаров клиент оплатил сразу,
    -- часть взял в долг — способ оплаты хранится на уровне позиции, а не
    -- всего чека целиком.
    payment_method ENUM('cash','installment') NOT NULL DEFAULT 'cash',
    KEY idx_sale_items_sale (sale_id),
    KEY idx_sale_items_product (product_id),
    CONSTRAINT fk_sale_items_sale    FOREIGN KEY (sale_id)    REFERENCES sales(id)    ON DELETE CASCADE,
    CONSTRAINT fk_sale_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Планы рассрочки (qarz) — привязаны к продаже
-- ---------------------------------------------------------------------
CREATE TABLE installment_plans (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sale_id         INT UNSIGNED NOT NULL,
    client_id       INT UNSIGNED NOT NULL,
    total_amount    DECIMAL(14,2) NOT NULL,
    down_payment    DECIMAL(14,2) NOT NULL DEFAULT 0,
    months          TINYINT UNSIGNED NOT NULL DEFAULT 1,
    monthly_amount  DECIMAL(14,2) NOT NULL,
    start_date      DATE NOT NULL,
    status          ENUM('active','paid','overdue','cancelled') NOT NULL DEFAULT 'active',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_plans_client (client_id),
    KEY idx_plans_status (status),
    CONSTRAINT fk_plans_sale   FOREIGN KEY (sale_id)   REFERENCES sales(id)   ON DELETE CASCADE,
    CONSTRAINT fk_plans_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Платежи по рассрочке
-- ---------------------------------------------------------------------
CREATE TABLE installment_payments (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id        INT UNSIGNED NOT NULL,
    amount         DECIMAL(14,2) NOT NULL,
    payment_method ENUM('cash','card') NOT NULL DEFAULT 'cash',
    paid_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    received_by    INT UNSIGNED NOT NULL,
    note           VARCHAR(255) NOT NULL DEFAULT '',
    KEY idx_payments_plan (plan_id),
    CONSTRAINT fk_payments_plan     FOREIGN KEY (plan_id)     REFERENCES installment_plans(id) ON DELETE CASCADE,
    CONSTRAINT fk_payments_receiver FOREIGN KEY (received_by) REFERENCES users(id)             ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Возвраты товара
-- Это базовая структура (до миграции 008). Миграция 009 добавляет сюда сумму
-- возврата, зачёт в долг и выданные деньги; исходная продажа при возврате
-- больше НЕ переписывается (см. App\Services\ReturnService).
-- ---------------------------------------------------------------------
CREATE TABLE returns (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sale_item_id  INT UNSIGNED NOT NULL,
    quantity      INT NOT NULL DEFAULT 1,
    reason        VARCHAR(255) NOT NULL DEFAULT '',
    user_id       INT UNSIGNED NOT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_returns_item (sale_item_id),
    CONSTRAINT fk_returns_item FOREIGN KEY (sale_item_id) REFERENCES sale_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_returns_user FOREIGN KEY (user_id)      REFERENCES users(id)      ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Журнал действий (кто что изменил — аудит)
-- ---------------------------------------------------------------------
CREATE TABLE activity_log (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED NULL,
    action        VARCHAR(100) NOT NULL,
    entity_type   VARCHAR(50)  NOT NULL,
    entity_id     INT UNSIGNED NULL,
    details       TEXT NULL,
    ip_address    VARCHAR(45)  NOT NULL DEFAULT '',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_log_user (user_id),
    KEY idx_log_entity (entity_type, entity_id),
    CONSTRAINT fk_log_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Журнал уведомлений (SMS / Telegram) — точка для будущей автоматизации.
-- Заполняется даже если реальный шлюз ещё не подключён (driver = 'log').
-- ---------------------------------------------------------------------
CREATE TABLE notifications_log (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id     INT UNSIGNED NULL,
    -- Кому ушло сообщение: самому клиенту (напоминание о долге) или
    -- сотрудникам/владельцу (уведомление о событии, например "продано в долг").
    -- Разделено, чтобы отправка одному не мешала троттлингу отправки другому.
    audience      ENUM('client','staff') NOT NULL DEFAULT 'client',
    channel       ENUM('sms','telegram','log') NOT NULL DEFAULT 'log',
    message       TEXT NOT NULL,
    status        ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notif_client (client_id),
    CONSTRAINT fk_notif_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- Начальные данные: только филиал.
-- Учётной записи владельца здесь НЕТ (и пароля по умолчанию тоже): при первом
-- открытии программы мастер /setup попросит владельца придумать логин и пароль.
-- ---------------------------------------------------------------------
INSERT INTO branches (id, name, city, address, phone, is_active) VALUES
  (1, 'ShopBase', '', '', '', 1);

