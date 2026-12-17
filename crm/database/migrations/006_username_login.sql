-- Миграция 006: обычный логин вместо номера телефона
-- Нужна ТОЛЬКО если уже импортировали schema.sql раньше.
-- Если ошибка "Duplicate column name" — колонка уже есть, пропустите.
--
-- Раньше входом в систему служил номер телефона сотрудника. Теперь это
-- обычный логин (имя пользователя), который владелец придумывает сам —
-- телефон остаётся только контактным полем и для входа больше не нужен.

ALTER TABLE users ADD COLUMN username VARCHAR(50) NOT NULL DEFAULT '' AFTER full_name;

-- Временное значение для уже существующих сотрудников — их логином станет
-- прежний номер телефона (можно сразу зайти под ним и сменить телефон
-- в базе на настоящий контактный, а логин поменять напрямую в БД при
-- необходимости). Владельцу нужно завести отдельного пользователя
-- `nishonova` с паролем `543210` (см. docs/SETUP.md) или переименовать
-- существующего владельца через одноразовый UPDATE.
UPDATE users SET username = phone WHERE username = '';

ALTER TABLE users ADD UNIQUE KEY uq_users_username (username);
ALTER TABLE users DROP INDEX uq_users_phone;
ALTER TABLE users MODIFY COLUMN phone VARCHAR(30) NOT NULL DEFAULT '';
