<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Ошибка бизнес-правила в денежной операции (пустой чек, нет товара, сумма больше остатка и т.п.).
 * Хранит ключ перевода и параметры — текст на нужном языке получает контроллер через message().
 */
final class FinanceException extends \RuntimeException
{
    /** @param array<string,mixed> $params */
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct($key);
    }

    public function message(): string
    {
        return function_exists('t') ? t($this->key, $this->params) : $this->key;
    }
}
