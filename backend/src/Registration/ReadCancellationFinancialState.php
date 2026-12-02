<?php

declare(strict_types=1);

namespace App\Registration;

use App\Payment\Repository\CancellationFinancialRepository;
use App\Registration\DTO\Output\CancellationFinancialOutputDTO;
use App\Registration\DTO\Output\CancellationPaymentOutputDTO;
use App\Registration\DTO\Output\CancellationRefundOutputDTO;
use App\Registration\DTO\Output\RegistrationCancellationOutputDTO;

/** Только чтение сохранённых фактов; никаких шлюзов, блокировок и новой отмены. */
final readonly class ReadCancellationFinancialState
{
    public function __construct(private CancellationFinancialRepository $facts)
    {
    }

    /** Вызывается после ограничения выдачи правами доступа.
     *  @param list<array<string, mixed>> $rows
     *  @return list<array<string, mixed>>
     */
    public function enrich(array $rows): array
    {
        $ids = [];
        $facts = [];
        foreach ($rows as $row) {
            if (null === $row['registration_id']) {
                continue;
            }
            if (array_key_exists('financial_snapshot', $row)) {
                // Персональные GET уже прочитали деньги и снимок отмены вместе
                // с местом одним SQL. Повторный SELECT смешал бы разные MVCC-снимки.
                $fact = json_decode($row['financial_snapshot'], true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($fact)) {
                    throw new \LogicException('Отсутствует финансовый снимок доступного места.');
                }
                $facts[] = $fact;
            } else {
                // Ответ команды отмены читает все финансовые факты одним SELECT.
                $ids[] = $row['registration_id'];
            }
        }
        $states = [];
        foreach (array_merge($facts, $this->facts->forSeats($ids)) as $fact) {
            $payments = array_map(CancellationPaymentOutputDTO::fromRow(...), json_decode($fact['payments'], true, flags: JSON_THROW_ON_ERROR));
            $refunds = array_map(CancellationRefundOutputDTO::fromRow(...), json_decode($fact['refunds'], true, flags: JSON_THROW_ON_ERROR));
            // Состав операций не выбирает заново учтённый платёж Payment.
            // Без снимка отмены доступны факты денег, но не результат отмены.
            if (null === $fact['cancellation_id']) {
                $states[$fact['registration_id']] = [
                    'cancellation' => null, 'financial' => null,
                    'payment' => $payments ?: null, 'refund' => $refunds ?: null,
                ];
                continue;
            }
            $states[$fact['registration_id']] = [
                'payment' => $payments ?: null,
                'refund' => $refunds ?: null,
                'cancellation' => RegistrationCancellationOutputDTO::fromResult(new CancellationResult(
                    $fact['cancellation_id'], $fact['registration_id'], $fact['group_id'],
                    (new \DateTimeImmutable($fact['cancelled_at']))->setTimezone(new \DateTimeZone('UTC')), $fact['actor_id'],
                    new \DateTimeImmutable($fact['starts_at_at_cancellation']),
                    CancellationRefundWindow::from($fact['refund_window']),
                )),
                'financial' => $this->project($fact),
            ];
        }
        foreach ($rows as &$row) {
            $row += $states[$row['registration_id'] ?? ''] ?? ['cancellation' => null, 'financial' => null];
        }

        return $rows;
    }

    /** @param array<string, mixed> $fact */
    private function project(array $fact): CancellationFinancialOutputDTO
    {
        $payments = json_decode($fact['payments'], true, flags: JSON_THROW_ON_ERROR);
        $refunds = json_decode($fact['refunds'], true, flags: JSON_THROW_ON_ERROR);
        $waiting = false;
        $noRefund = false;
        $uncovered = false;
        $failed = false;
        foreach ($payments as $payment) {
            $operations = array_values(array_filter($refunds, static fn (array $refund): bool => $refund['payment_id'] === $payment['payment_id']));
            $covered = 0;
            foreach ($operations as $operation) {
                if (in_array($operation['status'], ['reserved', 'uncertain', 'succeeded'], true)) {
                    $covered += (int) $operation['amount_minor'];
                }
            }
            $share = (int) $payment['amount_minor'];
            if (0 === $share) {
                continue;
            }
            if (in_array($payment['status'], ['created', 'uncertain', 'pending'], true)
                || (null === $payment['accounted_at'] && [] === $operations && ('succeeded' === $payment['status'] || $payment['signed_success']))) {
                // Даже окончательный отказ не скрывает уже принятое подписанное
                // уведомление об успехе, которое ещё не применено Payment.
                $waiting = true;
            }
            if (null !== $payment['accounted_at']) {
                if (null === $payment['captured_at']) {
                    $waiting = true;
                    continue;
                }
                $captured = new \DateTimeImmutable($payment['captured_at']);
                $cancelled = new \DateTimeImmutable($fact['cancelled_at']);
                $decision = CancellationRefundPolicy::decide($captured, $cancelled, new \DateTimeImmutable($fact['starts_at_at_cancellation']), (int) $payment['amount_minor']);
                $noRefund = $noRefund || ((int) $payment['amount_minor'] > 0 && 0 === $decision->refundAmountMinor);
                $uncovered = $uncovered || $covered < $decision->refundAmountMinor;
            } elseif ('succeeded' === $payment['status'] && null !== $payment['captured_at']) {
                // Неучтённое списание может быть полностью возвращено Payment
                // (избыточный платёж или невосстановленные места).
                $uncovered = $uncovered || $covered < $share;
            }
            $failed = $failed || ($covered < $share && in_array('failed', array_column($operations, 'status'), true));
        }
        $statuses = array_column(array_filter($refunds, static fn (array $refund): bool => (int) $refund['amount_minor'] > 0), 'status');
        $status = match (true) {
            $waiting => 'awaiting_reconciliation',
            in_array('reserved', $statuses, true), in_array('uncertain', $statuses, true) => 'refund_pending',
            $failed => 'refund_failed',
            $uncovered => 'awaiting_reconciliation',
            // Возврат лишней попытки не отменяет отказ по учтённой доле.
            $noRefund => 'no_refund',
            [] !== $statuses => 'refunded',
            default => 'not_required',
        };
        $reason = match ($status) {
            'no_refund' => 'less_than_24_hours',
            'not_required' => 0 === (int) $fact['price_amount_minor'] ? 'free_seat' : 'unpaid',
            default => null,
        };

        return new CancellationFinancialOutputDTO(
            $status, $reason,
            array_map(CancellationPaymentOutputDTO::fromRow(...), $payments),
            array_map(CancellationRefundOutputDTO::fromRow(...), $refunds),
        );
    }
}
