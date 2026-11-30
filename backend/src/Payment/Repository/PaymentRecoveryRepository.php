<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Выбирает незавершённые попытки и сохранённые данные для их восстановления.
 *
 * Сверка нужна для `created` (POST мог не покинуть EventHub), `uncertain`
 * (POST отправлен, но пригодного ответа нет) и `pending` (ссылка ещё допускает
 * оплату). Окончательные `failed`/`expired` не требуют восстановления,
 * а `succeeded` ожидает подписанного уведомления, а не ответа шлюза.
 *
 * Выборка не ограничивается локальным сроком брони и составом группы:
 * созданный до истечения платёж может быть списан позже. Повтор POST и чтение
 * по известному ID должны оставаться доступны. Сроки, предложения и места
 * здесь не меняются.
 *
 * Тело запроса читается только для восстановления, не журналируется
 * и не возвращается из HTTP-операций.
 */
final readonly class PaymentRecoveryRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Ограниченная выборка попыток со стабильным порядком для сверки.
     *
     * Сначала выбираются попытки с самым старым `updated_at`. После проверки
     * время обновляется, в том числе при повторном ожидании или review,
     * чтобы следующие порции доходили до остальных попыток.
     *
     * @return list<string>
     */
    public function unfinishedAttemptIds(int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('A recovery batch is at least one attempt.');
        }

        return array_map(
            static fn (mixed $id): string => (string) $id,
            $this->connection->fetchFirstColumn(
                "SELECT id::text FROM payment
                 WHERE status IN ('created', 'uncertain', 'pending')
                 ORDER BY updated_at, id
                 LIMIT ?",
                [$limit],
                [ParameterType::INTEGER],
            ),
        );
    }

    /**
     * Сохранённые данные для повтора исходного POST или чтения по известному ID.
     *
     * @return array{id: string, group_id: string, payment_version: int, gateway_payment_id: ?string, idempotency_key: string, request_body: string, amount_minor: int, currency: string}|null
     */
    public function attempt(string $paymentId): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT id::text AS id, group_id::text AS group_id, payment_version, gateway_payment_id,
                    idempotency_key, encode(request_body, 'hex') AS request_body_hex,
                    amount_minor::text AS amount_minor, currency
             FROM payment WHERE id = ?",
            [$paymentId],
        );
        if (false === $row) {
            return null;
        }

        $requestBody = hex2bin((string) $row['request_body_hex']);
        if (false === $requestBody) {
            throw new \LogicException('The stored payment request body is not readable.');
        }

        return [
            'id' => (string) $row['id'],
            'group_id' => (string) $row['group_id'],
            'payment_version' => (int) $row['payment_version'],
            'gateway_payment_id' => null === $row['gateway_payment_id'] ? null : (string) $row['gateway_payment_id'],
            'idempotency_key' => (string) $row['idempotency_key'],
            'request_body' => $requestBody,
            'amount_minor' => (int) $row['amount_minor'],
            'currency' => (string) $row['currency'],
        ];
    }
}
