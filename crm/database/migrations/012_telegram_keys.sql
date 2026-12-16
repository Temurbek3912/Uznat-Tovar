-- Этап 4.3: безопасные ссылки на Telegram-ботов.
-- Раньше QR вёл на «/start <номер карточки>»: любой, кто знал имя бота, мог перебрать номера и привязать
-- к своему Telegram чужого клиента (а через бот персонала — стать «сотрудником» и искать клиентов с долгами).
-- Теперь у каждого клиента и сотрудника свой случайный ключ (App\Core\BotLinks); ключ создаётся при первом
-- показе QR, владелец может его перевыпустить. Уже привязанные чаты остаются привязанными.
ALTER TABLE clients
    ADD COLUMN telegram_key VARCHAR(40) NULL AFTER telegram_chat_id,
    ADD UNIQUE KEY uq_clients_telegram_key (telegram_key);

ALTER TABLE users
    ADD COLUMN telegram_key VARCHAR(40) NULL AFTER telegram_chat_id,
    ADD UNIQUE KEY uq_users_telegram_key (telegram_key);
