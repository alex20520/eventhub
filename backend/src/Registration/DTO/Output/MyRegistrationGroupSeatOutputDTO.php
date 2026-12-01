<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Место в полном составе группы автора: снимок имени, email, статуса и
 * сохранённой цены. Действующее состояние резерва уже учитывает момент чтения.
 */
#[OA\Schema(required: ['registrationId', 'participant', 'status', 'amountMinor', 'currency', 'cancellation', 'financial'])]
final readonly class MyRegistrationGroupSeatOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $registrationId,
        #[OA\Property(ref: new Model(type: MyRegistrationParticipantOutputDTO::class, name: 'MyRegistrationParticipant'))]
        public MyRegistrationParticipantOutputDTO $participant,
        #[OA\Property(enum: ['pending_payment', 'confirmed', 'expired', 'cancelled'])]
        public string $status,
        #[OA\Property(
            description: 'Сохранённая стоимость места в копейках: число до 9007199254740991 включительно, выше точная десятичная строка.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты; null для бесплатного места.')]
        public ?string $currency,
        #[OA\Property(ref: new Model(type: RegistrationCancellationOutputDTO::class, name: 'RegistrationCancellation'), nullable: true)]
        public ?RegistrationCancellationOutputDTO $cancellation,
        #[OA\Property(ref: new Model(type: CancellationFinancialOutputDTO::class, name: 'CancellationFinancial'), description: 'Текущая обработка сохранённой отмены; null без снимка отмены.', nullable: true)]
        public ?CancellationFinancialOutputDTO $financial,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $amount = (int) $row['price_amount_minor'];

        return new self(
            registrationId: (string) $row['registration_id'],
            participant: new MyRegistrationParticipantOutputDTO(
                (string) $row['participant_name_snapshot'],
                (string) $row['participant_email_snapshot'],
            ),
            status: (string) $row['effective_status'],
            amountMinor: $amount <= 9007199254740991 ? $amount : (string) $amount,
            currency: null === $row['price_currency'] ? null : (string) $row['price_currency'],
            cancellation: $row['cancellation'] ?? null,
            financial: $row['financial'] ?? null,
        );
    }
}
