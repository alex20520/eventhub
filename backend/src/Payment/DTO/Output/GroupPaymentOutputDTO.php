<?php

declare(strict_types=1);

namespace App\Payment\DTO\Output;

use OpenApi\Attributes as OA;

/**
 * The result of one group-payment command.
 *
 * `status` is the external payment fact for this attempt. `redirectUrl` is the
 * only payable offer: it is present exclusively when this attempt is still the
 * offered attempt of the group's current composition version, its original hold
 * has not passed and no success is accounted for the group. `paymentVersion`
 * belongs to the attempt and `currentPaymentVersion` is the group's version at
 * response time, so a client can tell a superseded attempt from a current one
 * without inventing a second payment.
 */
#[OA\Schema(required: [
    'groupId',
    'paymentId',
    'paymentVersion',
    'currentPaymentVersion',
    'attemptNumber',
    'status',
    'amountMinor',
    'currency',
    'holdExpiresAt',
    'redirectUrl',
    'createdAt',
])]
final readonly class GroupPaymentOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        #[OA\Property(format: 'uuid')]
        public string $paymentId,
        #[OA\Property(description: 'Версия состава, для которой сохранена эта попытка.')]
        public int $paymentVersion,
        #[OA\Property(description: 'Текущая версия оплачиваемого состава группы на момент ответа.')]
        public int $currentPaymentVersion,
        #[OA\Property(description: 'Порядковый номер попытки внутри группы, начиная с 1.')]
        public int $attemptNumber,
        #[OA\Property(
            description: 'Внешний факт попытки: created — POST ещё не отправлен, uncertain — результат неизвестен, pending — шлюз ждёт оплаты, succeeded — оплачено, failed/expired — окончательный отказ. Статус не подтверждает места.',
            enum: ['created', 'uncertain', 'pending', 'succeeded', 'failed', 'expired'],
        )]
        public string $status,
        #[OA\Property(
            description: 'Сумма сохранённого снимка мест в копейках: число до 9007199254740991 включительно, выше точная десятичная строка.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 1, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты сохранённого снимка мест.')]
        public string $currency,
        #[OA\Property(format: 'date-time', description: 'Исходный срок брони группы, для которого сохранена попытка. Новый срок не создаётся.')]
        public string $holdExpiresAt,
        #[OA\Property(
            format: 'uri',
            nullable: true,
            description: 'Ссылка на страницу оплаты шлюза. Присутствует только для предлагаемой попытки актуальной версии с действующим исходным сроком и без учтённой оплаты; null означает, что платить по этой попытке сейчас нельзя.',
        )]
        public ?string $redirectUrl,
        #[OA\Property(format: 'date-time')]
        public string $createdAt,
    ) {
    }
}
