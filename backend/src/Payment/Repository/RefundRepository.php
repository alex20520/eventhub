<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use App\Payment\RefundScope;
use App\Payment\RefundStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Читает и суммирует сохранённые возвраты одного платежа и данные письма о возврате.
 *
 * Чтения выполняются под блокировкой строки платежа, поэтому сумма уже
 * назначенных возвратов и проверка дублей видят одно состояние денег.
 * Репозиторий не фиксирует изменения: транзакцией владеет сценарий.
 */
final readonly class RefundRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Сохранённое намерение по ключу бизнес-доли платежа.
     *
     * @return array{id: string, amount_minor: int}|null
     */
    public function findByShare(string $paymentId, string $shareKey): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id::text AS id, amount_minor::text AS amount_minor
             FROM refund WHERE payment_id = ? AND share_key = ?',
            [$paymentId, $shareKey],
        );

        if (false === $row) {
            return null;
        }

        return ['id' => (string) $row['id'], 'amount_minor' => (int) $row['amount_minor']];
    }

    /**
     * Сумма назначенных, неопределённых и завершённых возвратов платежа.
     *
     * Окончательно отказавший возврат не учитывается: деньги по нему не
     * возвращены. Сумма читается точной десятичной строкой PostgreSQL.
     */
    public function committedAmountMinor(string $paymentId): int
    {
        $sum = $this->connection->fetchOne(
            'SELECT COALESCE(SUM(amount_minor), 0)::text FROM refund WHERE payment_id = ? AND status IN (?)',
            [$paymentId, self::countingStatuses()],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );

        return (int) $sum;
    }

    /**
     * Сумма назначенных, неопределённых и завершённых возвратов по одному месту.
     *
     * Одна физическая доля возвращается один раз: сумма операций по месту,
     * включая другие основания, не превышает его снимок из разбивки попытки.
     */
    public function committedSeatAmountMinor(string $paymentId, string $registrationId): int
    {
        $sum = $this->connection->fetchOne(
            'SELECT COALESCE(SUM(amount_minor), 0)::text FROM refund
             WHERE payment_id = ? AND registration_id = ? AND status IN (?)',
            [$paymentId, $registrationId, self::countingStatuses()],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING],
        );

        return (int) $sum;
    }

    public function hasAny(string $paymentId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM refund WHERE payment_id = ? LIMIT 1',
            [$paymentId],
        );
    }

    public function hasScope(string $paymentId, RefundScope $scope): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM refund WHERE payment_id = ? AND scope = ? LIMIT 1',
            [$paymentId, $scope->value],
        );
    }

    /**
     * Получатель письма (представитель, а не участник места) и снимок мероприятия.
     *
     * @return array{recipient_email: string, event_id: string, event_title: string, starts_at: string, timezone: string}|null
     */
    public function noticeContext(string $paymentId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.normalized_email, e.source_id, e.title, e.starts_at, e.timezone
             FROM payment p
             JOIN registration_group g ON g.id = p.group_id
             JOIN event_content e ON e.source_id = g.event_id
             JOIN identity_user u ON u.id = g.created_by
             WHERE p.id = ?',
            [$paymentId],
        );

        if (false === $row) {
            return null;
        }

        return [
            'recipient_email' => (string) $row['normalized_email'],
            'event_id' => (string) $row['source_id'],
            'event_title' => (string) $row['title'],
            'starts_at' => (string) $row['starts_at'],
            'timezone' => (string) $row['timezone'],
        ];
    }

    /**
     * Состояния возвратов, которые уже уменьшают доступные деньги платежа.
     *
     * @return list<string>
     */
    private static function countingStatuses(): array
    {
        return array_map(
            static fn (RefundStatus $status): string => $status->value,
            RefundStatus::countingAgainstPayment(),
        );
    }
}
