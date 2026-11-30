<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * Ответ 4xx на создание, повтор или чтение платежа.
 *
 * Не является подтверждённым отказом в оплате: ответ прокси, ограничителя
 * запросов или прежней попытки не исключает, что предыдущий POST создал платёж.
 * Вызывающий код сохраняет попытку, ключ и точное тело для восстановления,
 * не снимая предложение и не разрешая второе списание.
 */
final class GatewayHttpRejection extends \RuntimeException
{
    public function __construct(
        public readonly int $httpStatus,
        string $message,
    ) {
        parent::__construct($message);
    }
}
