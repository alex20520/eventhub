<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['status', 'reason', 'payments', 'refunds'])]
final readonly class CancellationFinancialOutputDTO
{
    /** @param list<CancellationPaymentOutputDTO> $payments
     *  @param list<CancellationRefundOutputDTO> $refunds
     */
    public function __construct(
        #[OA\Property(description: 'Актуальный результат обработки отмены; не изменяет сохранённый снимок.', enum: ['not_required', 'awaiting_reconciliation', 'no_refund', 'refund_pending', 'refunded', 'refund_failed'])]
        public string $status,
        #[OA\Property(description: 'Причина not_required или no_refund; null для незавершённой обработки и операций возврата.', enum: ['free_seat', 'unpaid', 'less_than_24_hours', null], nullable: true)]
        public ?string $reason,
        #[OA\Property(description: 'Попытки, включавшие только долю этого места. Пустой список — нет сохранённой операции; uncertain — неизвестный исход существующей.', type: 'array', items: new OA\Items(ref: new Model(type: CancellationPaymentOutputDTO::class, name: 'CancellationPayment')))]
        public array $payments,
        #[OA\Property(description: 'Операции возврата доли места. Пустой список не доказывает отсутствие права на будущий возврат.', type: 'array', items: new OA\Items(ref: new Model(type: CancellationRefundOutputDTO::class, name: 'CancellationRefund')))]
        public array $refunds,
    ) {
    }
}
