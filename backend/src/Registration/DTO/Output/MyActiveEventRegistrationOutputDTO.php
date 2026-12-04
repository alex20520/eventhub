<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['registrationId', 'groupId', 'status', 'holdExpiresAt'], additionalProperties: false, oneOf: [
    new OA\Schema(required: ['registrationId', 'groupId', 'status', 'holdExpiresAt'], additionalProperties: false, properties: [
        new OA\Property(property: 'registrationId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'groupId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'status', type: 'string', enum: ['confirmed']),
        new OA\Property(property: 'holdExpiresAt', type: 'string', format: 'date-time', nullable: true),
    ]),
    new OA\Schema(required: ['registrationId', 'groupId', 'status', 'holdExpiresAt'], additionalProperties: false, properties: [
        new OA\Property(property: 'registrationId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'groupId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending_payment']),
        new OA\Property(property: 'holdExpiresAt', type: 'string', format: 'date-time'),
    ]),
])]
final readonly class MyActiveEventRegistrationOutputDTO
{
    public function __construct(
        #[OA\Property(type: 'string', format: 'uuid')]
        public string $registrationId,
        #[OA\Property(type: 'string', enum: ['confirmed', 'pending_payment'])]
        public string $status,
        #[OA\Property(type: 'string', format: 'date-time', nullable: true)]
        public ?string $holdExpiresAt,
        #[OA\Property(type: 'string', format: 'uuid')]
        public string $groupId,
    ) {
        if (('pending_payment' === $status && null === $holdExpiresAt)
            || !in_array($status, ['confirmed', 'pending_payment'], true)) {
            throw new \InvalidArgumentException('Invalid active event registration state.');
        }
    }
}
