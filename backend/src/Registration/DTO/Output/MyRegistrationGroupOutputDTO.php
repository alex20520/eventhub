<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Группа личного кабинета для её автора: полный состав, сохранённые цены мест,
 * валюта группы, первоначальный срок брони и актуальное мероприятие.
 */
#[OA\Schema(required: ['groupId', 'eventId', 'isGroupAuthor', 'event', 'seats', 'amountMinor', 'currency', 'holdExpiresAt'])]
final readonly class MyRegistrationGroupOutputDTO
{
    /** @param list<MyRegistrationGroupSeatOutputDTO> $seats */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        public string $eventId,
        #[OA\Property(description: 'Текущий пользователь — автор этой группы: сервер сравнивает его с created_by группы. Значение не зависит от email мест, participantId, роли или состояния оплаты.')]
        public bool $isGroupAuthor,
        #[OA\Property(type: 'string', enum: ['self', 'group'])]
        public string $registrationMode,
        #[OA\Property(ref: new Model(type: MyRegistrationEventOutputDTO::class, name: 'MyRegistrationEvent'))]
        public MyRegistrationEventOutputDTO $event,
        #[OA\Property(type: 'array', minItems: 1, maxItems: 5, items: new OA\Items(ref: new Model(type: MyRegistrationGroupSeatOutputDTO::class, name: 'MyRegistrationGroupSeat')))]
        public array $seats,
        #[OA\Property(
            description: 'Сумма оставшихся мест по сохранённым ценам в копейках: число до 9007199254740991 включительно, выше точная десятичная строка. Отменённые и истёкшие места в сумму не входят.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты сохранённых мест группы; null для бесплатной группы.')]
        public ?string $currency,
        #[OA\Property(format: 'date-time', description: 'Первоначальный срок брони группы; null для бесплатной группы.')]
        public ?string $holdExpiresAt,
    ) {
    }

    /**
     * Строки одной проекции: полный состав группы и сумма оставшихся мест по
     * сохранённым ценам посчитаны по одному моменту чтения.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     */
    public static function fromRows(array $rows): self
    {
        $first = $rows[0];

        return new self(
            groupId: (string) $first['group_id'],
            registrationMode: $first['registration_mode'],
            eventId: (string) $first['event_id'],
            // PostgreSQL отдаёт булев тип как bool или 't'/'f'; авторство уже
            // посчитано проекцией по created_by группы.
            isGroupAuthor: in_array($first['is_group_author'], [true, 1, '1', 't'], true),
            event: MyRegistrationEventOutputDTO::fromRow($first),
            seats: array_map(static fn (array $row): MyRegistrationGroupSeatOutputDTO => MyRegistrationGroupSeatOutputDTO::fromRow($row), $rows),
            amountMinor: self::exactAmount((string) $first['group_amount_minor']),
            currency: null === $first['group_currency'] ? null : (string) $first['group_currency'],
            holdExpiresAt: null === $first['group_hold_expires_at'] ? null : (new \DateTimeImmutable((string) $first['group_hold_expires_at']))->format(\DateTimeInterface::RFC3339),
        );
    }

    /**
     * Сумма приходит из numeric строкой, чтобы не потерять точность: целым она
     * передаётся только внутри диапазона PHP, а выше максимально безопасного
     * целого — точной десятичной строкой.
     */
    private static function exactAmount(string $minor): int|string
    {
        if (strlen($minor) > 19 || (19 === strlen($minor) && strcmp($minor, (string) PHP_INT_MAX) > 0)) {
            return $minor;
        }
        $amount = (int) $minor;

        return $amount <= 9007199254740991 ? $amount : (string) $amount;
    }
}
