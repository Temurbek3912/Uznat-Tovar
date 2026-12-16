-- Этап 4.5: бот персонала по ролям. Сообщения сотрудникам (Z-отчёт, итог дня, тревоги, утренний список)
-- тоже идут через очередь (NotificationQueue): кнопка «Закрыть смену» не ждёт ответа Telegram, а без
-- интернета ничего не зависает. У сообщения сотруднику чат хранится в самой строке очереди.
ALTER TABLE notifications_log
    ADD COLUMN chat_id VARCHAR(32) NULL AFTER client_id,
    ADD COLUMN user_id INT UNSIGNED NULL AFTER chat_id;
