<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['allowed', 'reason', 'cutoffAt', 'financialConsequence'])]
final readonly class RegistrationCancelActionOutputDTO
{
    public function __construct(
        #[OA\Property(description: 'Снимок разрешения на точный момент чтения. Команда повторно проверяет право и время после блокировки; принятая отмена сразу освобождает место независимо от возврата.')]
        public bool $allowed,
        #[OA\Property(enum: ['cancelled', 'expired', 'cancellation_closed', null], nullable: true)]
        public ?string $reason,
        #[OA\Property(format: 'date-time', description: 'Актуальное начало минус 15 минут; точное совпадение с границей допускает отмену.')]
        public string $cutoffAt,
        #[OA\Property(ref: new Model(type: CancellationConsequenceOutputDTO::class, name: 'CancellationConsequence'), description: 'Прогноз предстоящей отмены по точному моменту preview, без внешних вызовов; null при запрете. Получатель возврата — плательщик группы.', nullable: true)]
        public ?CancellationConsequenceOutputDTO $financialConsequence,
    ) {
    }
}
