<?php

declare(strict_types=1);

namespace App\Payment\DTO\Output;

use App\Payment\Money;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Read-only payment status of one registration group for its author.
 *
 * The whole answer is one database snapshot: the group version, the seats, the
 * payable sum and the payment attempt are selected at the same read instant, so
 * a composition version is never mixed with money or an attempt of another
 * version. Nothing is created, recovered, confirmed or polled to build it.
 *
 * The three state groups stay separate on purpose:
 * - `seats` — per-seat stored state and the state effective at the read
 *   instant, with saved price snapshots;
 * - `payment` — the visible stored gateway fact (absent when `null`, which is
 *   not the same as `created` or `uncertain`), including capture, accounting
 *   and inbox facts; it is selected by the documented precedence in
 *   `GroupPaymentStatusPayment` and is not an accounting decision;
 * - `offer` — at most the one link the checkout may send the payer to; it
 *   always belongs to the attempt actually offered for the current version.
 */
#[OA\Schema(required: [
    'groupId',
    'eventId',
    'paymentVersion',
    'amountMinor',
    'currency',
    'holdExpiresAt',
    'seats',
    'payment',
    'offer',
])]
final readonly class GroupPaymentStatusOutputDTO
{
    /** @param list<GroupPaymentStatusSeatOutputDTO> $seats */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        #[OA\Property(description: 'Публичный идентификатор мероприятия (source_id Битрикса).')]
        public string $eventId,
        #[OA\Property(description: 'Текущая версия оплачиваемого состава группы на момент чтения. Её передаёт клиент при создании оплаты.')]
        public int $paymentVersion,
        #[OA\Property(
            description: 'Сумма сохранённых цен мест текущего оплачиваемого состава в копейках: число до 9007199254740991 включительно, выше точная десятичная строка. Отменённые места и места с истёкшим исходным сроком в сумму не входят — у просроченной брони сумма 0, а сохранённые цены мест остаются в `seats` как информационные. Текущая цена Битрикса не используется.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты сохранённых цен мест группы; null для бесплатной группы.')]
        public ?string $currency,
        #[OA\Property(format: 'date-time', description: 'Первоначальный срок брони группы; null для бесплатной группы. Просроченный срок не продлевается.')]
        public ?string $holdExpiresAt,
        #[OA\Property(type: 'array', maxItems: 5, items: new OA\Items(ref: new Model(type: GroupPaymentStatusSeatOutputDTO::class, name: 'GroupPaymentStatusSeat')))]
        public array $seats,
        #[OA\Property(
            description: 'Финансовый факт сохранённой попытки по документированному приоритету: сначала учтённая попытка, затем записанный или уже принятый успех, ждущий применения, затем неразрешённая `created`/`uncertain` попытка, затем предлагаемая попытка текущей версии или последняя сохранённая. Так известная оплата старой попытки не скрывается новой, а ожидающая применения не выдаётся за решение о единственном платеже. `null` — попыток нет; это отличается от `created`/`uncertain`.',
            anyOf: [
                new OA\Schema(ref: new Model(type: GroupPaymentStatusPaymentOutputDTO::class, name: 'GroupPaymentStatusPayment')),
                new OA\Schema(type: 'null'),
            ],
        )]
        public ?GroupPaymentStatusPaymentOutputDTO $payment,
        #[OA\Property(
            description: 'Действующее предложение оплаты: ссылка шлюза именно фактически предлагаемой попытки текущей версии (даже если видимый финансовый факт относится к другой попытке), с действующим исходным сроком, непустым оплачиваемым составом и без учтённой, известной или неразрешённой оплаты любой попытки группы. `null` — платить сейчас нечего или нельзя; чтение статуса из-за пустого предложения к шлюзу не обращается.',
            anyOf: [
                new OA\Schema(ref: new Model(type: GroupPaymentStatusOfferOutputDTO::class, name: 'GroupPaymentStatusOffer')),
                new OA\Schema(type: 'null'),
            ],
        )]
        public ?GroupPaymentStatusOfferOutputDTO $offer,
    ) {
    }

    /**
     * @param non-empty-list<array<string, mixed>> $rows one read snapshot:
     *                                                         group, attempt and one row per seat
     */
    public static function fromRows(array $rows): self
    {
        $first = $rows[0];
        $seats = [];
        foreach ($rows as $row) {
            if (null === $row['registration_id']) {
                continue;
            }
            $seats[] = GroupPaymentStatusSeatOutputDTO::fromRow($row);
        }
        $payment = null === $first['fact_payment_id'] ? null : GroupPaymentStatusPaymentOutputDTO::fromRow($first);
        $pendingSeats = 0;
        foreach ($seats as $seat) {
            if ('pending_payment' === $seat->effectiveStatus) {
                ++$pendingSeats;
            }
        }

        return new self(
            groupId: (string) $first['group_id'],
            eventId: (string) $first['event_id'],
            paymentVersion: (int) $first['payment_version'],
            amountMinor: Money::wireNumeric((string) $first['amount_minor']),
            currency: null === $first['currency'] ? null : (string) $first['currency'],
            holdExpiresAt: null === $first['hold_expires_at'] ? null : (new \DateTimeImmutable((string) $first['hold_expires_at']))->format(\DateTimeInterface::RFC3339),
            seats: $seats,
            payment: $payment,
            offer: self::offer($first, $pendingSeats),
        );
    }

    /**
     * Only the attempt actually offered for the current composition can be
     * paid, and only while the payer may still follow its link.
     *
     * The link always belongs to that stored offered attempt, not to the attempt
     * shown as the financial fact. It is returned only while the offered attempt
     * still waits for the payer, its own saved original deadline and the group
     * hold are active at the read instant and the composition still contains a
     * payable seat. Any blocking stored fact suppresses it: an accounted
     * success, a recorded or received success that still awaits application, and
     * a `created` or `uncertain` attempt of any version. `created` is unresolved
     * because the process may end after the gateway committed the POST and
     * before the attempt became `uncertain`, so it cannot prove that no money
     * moved. The gateway is never asked whether an empty offer should be filled.
     *
     * @param array<string, mixed> $row
     */
    private static function offer(array $row, int $pendingSeats): ?GroupPaymentStatusOfferOutputDTO
    {
        if (null === $row['offered_payment_id']
            || 'pending' !== $row['offered_status']
            || null === $row['offered_redirect_url']
            || 0 !== (int) $row['blocked_attempts']
            || $pendingSeats < 1
            || !self::flag($row['hold_active'])
            || !self::flag($row['offered_hold_active'])
        ) {
            return null;
        }

        return new GroupPaymentStatusOfferOutputDTO((string) $row['offered_payment_id'], (string) $row['offered_redirect_url']);
    }

    /** PostgreSQL booleans arrive as native bool or as `t`/`f` text. */
    private static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't'], true);
    }
}
