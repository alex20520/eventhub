<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Registration\CancellationResult;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Ответ команды отмены: именованная оболочка вокруг принятого решения. */
#[OA\Schema(required: ['cancellation', 'refunds', 'financial'])]
final readonly class CancelRegistrationResponseOutputDTO
{
    /** @param list<CancellationRefundOutputDTO> $refunds */
    public function __construct(
        #[OA\Property(ref: new Model(type: RegistrationCancellationOutputDTO::class, name: 'RegistrationCancellation'))]
        public RegistrationCancellationOutputDTO $cancellation,
        #[OA\Property(
            type: 'array',
            description: 'Текущие сохранённые возвраты доли места. Пустой список означает отсутствие операции возврата, а не отсутствие списания или отказ в возврате. Чтение не вызывает шлюз.',
            items: new OA\Items(ref: new Model(type: CancellationRefundOutputDTO::class, name: 'CancellationRefund')),
        )]
        public array $refunds,
        #[OA\Property(ref: new Model(type: CancellationFinancialOutputDTO::class, name: 'CancellationFinancial'))]
        public CancellationFinancialOutputDTO $financial,
    ) {
    }

    public static function fromResult(CancellationResult $result, CancellationFinancialOutputDTO $financial): self
    {
        return new self(RegistrationCancellationOutputDTO::fromResult($result), $financial->refunds, $financial);
    }
}
