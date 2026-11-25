<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Registration\GroupResult;
use App\Registration\SeatResult;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['groupId', 'eventId', 'seats', 'amountMinor', 'holdExpiresAt'])]
final readonly class RegistrationOutputDTO
{
    /** @param list<RegistrationSeatOutputDTO> $seats */
    public function __construct(
        public string $groupId,
        public string $eventId,
        #[OA\Property(type: 'array', minItems: 1, maxItems: 5, items: new OA\Items(ref: new Model(type: RegistrationSeatOutputDTO::class, name: 'RegistrationSeatView')))]
        public array $seats,
        #[OA\Property(
            description: 'Сумма заявки в копейках: число до 9007199254740991 включительно, выше точная десятичная строка.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(format: 'date-time', description: 'Общий срок платного резерва; null для бесплатной заявки.')]
        public ?string $holdExpiresAt,
        public ?string $currency = null,
    ) {
    }

    public static function fromResult(GroupResult $result): self
    {
        return new self(
            groupId: $result->groupId,
            eventId: $result->eventId,
            seats: array_map(static fn (SeatResult $seat): RegistrationSeatOutputDTO => RegistrationSeatOutputDTO::fromSeat($seat), $result->seats),
            amountMinor: $result->amountMinor <= 9007199254740991 ? $result->amountMinor : (string) $result->amountMinor,
            holdExpiresAt: $result->holdExpiresAt?->format(\DateTimeInterface::RFC3339),
            currency: $result->currency,
        );
    }
}
