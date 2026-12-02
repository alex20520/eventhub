<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['status', 'reason', 'amountMinor', 'currency'])]
final readonly class CancellationConsequenceOutputDTO
{
    public function __construct(
        #[OA\Property(enum: ['not_required', 'full_refund', 'no_refund', 'awaiting_reconciliation'])]
        public string $status,
        #[OA\Property(enum: ['free_seat', 'unpaid', 'less_than_24_hours', null], nullable: true)]
        public ?string $reason,
        #[OA\Property(description: 'Прогноз суммы возврата доли места из учтённой попытки: 0 без возврата, null до сверки. Большие суммы — точные десятичные строки.', oneOf: [
            new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
            new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            new OA\Schema(type: 'null'),
        ])]
        public int|string|null $amountMinor,
        #[OA\Property(description: 'Валюта доли места; null у бесплатного места.')]
        public ?string $currency,
    ) {
    }
}
