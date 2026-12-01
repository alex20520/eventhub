<?php

declare(strict_types=1);

namespace App\Registration;

use App\Registration\Entity\RegistrationCancellation;

/** Принятое решение отмены: исходная операция и повтор возвращают одни и те же факты. */
final readonly class CancellationResult
{
    public function __construct(
        public string $cancellationId,
        public string $registrationId,
        public string $groupId,
        public \DateTimeImmutable $cancelledAt,
        public string $actorId,
        public \DateTimeImmutable $startsAtAtCancellation,
        public CancellationRefundWindow $refundWindow,
    ) {
    }

    public static function fromSnapshot(RegistrationCancellation $cancellation): self
    {
        return new self(
            $cancellation->getCancellationId(),
            $cancellation->getRegistration()->getId(),
            $cancellation->getRegistration()->getGroup()->getId(),
            $cancellation->getCancelledAt(),
            $cancellation->getActorId(),
            $cancellation->getStartsAtAtCancellation(),
            $cancellation->getRefundWindow(),
        );
    }
}
