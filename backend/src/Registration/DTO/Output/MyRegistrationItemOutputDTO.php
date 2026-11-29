<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Место в списке личного кабинета. Строка выборки приходит из одной SQL-проекции
 * вместе с общим числом доступных мест, поэтому фактическое состояние брони
 * (`effective_status`) уже учитывает момент чтения.
 */
#[OA\Schema(required: ['registrationId', 'groupId', 'eventId', 'participant', 'event', 'status', 'createdAt', 'holdExpiresAt', 'amountMinor', 'currency'])]
final readonly class MyRegistrationItemOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $registrationId,
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        public string $eventId,
        #[OA\Property(ref: new Model(type: MyRegistrationParticipantOutputDTO::class, name: 'MyRegistrationParticipant'))]
        public MyRegistrationParticipantOutputDTO $participant,
        #[OA\Property(ref: new Model(type: MyRegistrationEventOutputDTO::class, name: 'MyRegistrationEvent'))]
        public MyRegistrationEventOutputDTO $event,
        #[OA\Property(enum: ['pending_payment', 'confirmed', 'expired', 'cancelled'])]
        public string $status,
        #[OA\Property(format: 'date-time')]
        public string $createdAt,
        #[OA\Property(format: 'date-time', description: 'Срок брони места; null для бесплатного места.')]
        public ?string $holdExpiresAt,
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
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $amount = (int) $row['price_amount_minor'];

        return new self(
            registrationId: (string) $row['registration_id'],
            groupId: (string) $row['group_id'],
            eventId: (string) $row['event_id'],
            participant: new MyRegistrationParticipantOutputDTO(
                (string) $row['participant_name_snapshot'],
                (string) $row['participant_email_snapshot'],
            ),
            event: MyRegistrationEventOutputDTO::fromRow($row),
            // Просроченная бронь перестаёт быть действующей по моменту чтения,
            // даже если фоновый обработчик ещё не сохранил expired.
            status: (string) $row['effective_status'],
            createdAt: (new \DateTimeImmutable((string) $row['created_at']))->format(\DateTimeInterface::RFC3339),
            holdExpiresAt: null === $row['hold_expires_at'] ? null : (new \DateTimeImmutable((string) $row['hold_expires_at']))->format(\DateTimeInterface::RFC3339),
            amountMinor: $amount <= 9007199254740991 ? $amount : (string) $amount,
            currency: null === $row['price_currency'] ? null : (string) $row['price_currency'],
        );
    }
}
