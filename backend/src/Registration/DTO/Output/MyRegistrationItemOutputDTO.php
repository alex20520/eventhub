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
#[OA\Schema(required: ['registrationId', 'groupId', 'eventId', 'isGroupAuthor', 'participant', 'event', 'status', 'createdAt', 'holdExpiresAt', 'amountMinor', 'currency', 'cancellation', 'financial', 'payment', 'refund', 'actions'])]
final readonly class MyRegistrationItemOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $registrationId,
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        public string $eventId,
        #[OA\Property(description: 'Текущий пользователь — автор группы этого места: сервер сравнивает его с created_by группы. Значение не выводится из email места, participantId, роли или состояния оплаты.')]
        public bool $isGroupAuthor,
        #[OA\Property(type: 'string', enum: ['self', 'group', null], nullable: true)]
        public ?string $registrationMode,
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
        #[OA\Property(ref: new Model(type: RegistrationCancellationOutputDTO::class, name: 'RegistrationCancellation'), nullable: true)]
        public ?RegistrationCancellationOutputDTO $cancellation,
        #[OA\Property(ref: new Model(type: CancellationFinancialOutputDTO::class, name: 'CancellationFinancial'), description: 'Текущая обработка сохранённой отмены; null без снимка отмены.', nullable: true)]
        public ?CancellationFinancialOutputDTO $financial,
        /** @var null|list<CancellationPaymentOutputDTO> */
        #[OA\Property(description: 'Все сохранённые попытки, включавшие только долю этого места, по номеру попытки. null — операций нет; created/uncertain — результат существующей попытки неизвестен. Чтение не выбирает учтённый платёж.', type: 'array', minItems: 1, items: new OA\Items(ref: new Model(type: CancellationPaymentOutputDTO::class, name: 'CancellationPayment')), nullable: true)]
        public ?array $payment,
        /** @var null|list<CancellationRefundOutputDTO> */
        #[OA\Property(description: 'Все операции возврата доли места, по времени создания и ID. null — операции нет; reserved/uncertain не означают завершённый возврат.', type: 'array', minItems: 1, items: new OA\Items(ref: new Model(type: CancellationRefundOutputDTO::class, name: 'CancellationRefund')), nullable: true)]
        public ?array $refund,
        #[OA\Property(ref: new Model(type: RegistrationActionsOutputDTO::class, name: 'RegistrationActions'))]
        public RegistrationActionsOutputDTO $actions,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $amount = (int) $row['price_amount_minor'];

        return new self(
            registrationId: (string) $row['registration_id'],
            groupId: (string) $row['group_id'],
            registrationMode: in_array($row['is_group_author'], [true, 1, '1', 't'], true) ? $row['registration_mode'] : null,
            eventId: (string) $row['event_id'],
            // PostgreSQL отдаёт булев тип как bool или 't'/'f'; авторство уже
            // посчитано проекцией по created_by группы.
            isGroupAuthor: in_array($row['is_group_author'], [true, 1, '1', 't'], true),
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
            cancellation: $row['cancellation'] ?? null,
            financial: $row['financial'] ?? null,
            payment: $row['payment'] ?? null,
            refund: $row['refund'] ?? null,
            actions: $row['actions'],
        );
    }
}
