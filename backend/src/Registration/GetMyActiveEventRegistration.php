<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\DTO\Output\MyActiveEventRegistrationOutputDTO;
use App\Registration\DTO\Output\MyActiveEventRegistrationResponseOutputDTO;
use App\Registration\Repository\MyRegistrationRepository;

final readonly class GetMyActiveEventRegistration
{
    public function __construct(private MyRegistrationRepository $seats)
    {
    }

    public function find(Participant $user, string $eventId): MyActiveEventRegistrationResponseOutputDTO
    {
        $row = $this->seats->ownActiveForEvent($user, $eventId);

        return new MyActiveEventRegistrationResponseOutputDTO(null === $row ? null : new MyActiveEventRegistrationOutputDTO(
            $row['registration_id'],
            $row['status'],
            null === $row['hold_expires_at'] ? null : new \DateTimeImmutable($row['hold_expires_at'])->format(\DateTimeInterface::ATOM),
            $row['group_id'],
        ));
    }
}
