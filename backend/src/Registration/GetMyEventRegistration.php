<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\DTO\Output\MyRegistrationGroupResponseOutputDTO;
use App\Registration\DTO\Output\MyRegistrationResponseOutputDTO;
use App\Registration\Repository\MyRegistrationRepository;

final readonly class GetMyEventRegistration
{
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private MyRegistrationRepository $registrations,
        private GetMyRegistrationGroup $groups,
        private GetMyRegistration $seats,
        private RegistrationAccess $access,
    ) {
    }

    public function find(Participant $user, string $groupId, string $locale): MyRegistrationGroupResponseOutputDTO|MyRegistrationResponseOutputDTO|null
    {
        if (1 !== preg_match(self::UUID, $groupId)) {
            return null;
        }
        $group = $this->registrations->findGroup($groupId);
        if (null === $group) {
            return null;
        }
        if ($this->access->canViewGroup($user, $group)) {
            $projection = $this->groups->find($user, $groupId, $locale);
            if (null !== $projection && 'self' === $projection->group->registrationMode) {
                $seatId = $this->registrations->ownSeatInGroup($user, $groupId);
                if ($seatId === $projection->group->seats[0]->registrationId) {
                    return $this->seats->find($user, $seatId, $locale);
                }
            }

            return $projection;
        }

        // Личное место выбирается по подтверждённому email до чтения проекции;
        // полная группа и общие платежи приглашённому не сериализуются.
        $seatId = $this->registrations->ownSeatInGroup($user, $groupId);

        return null === $seatId ? null : $this->seats->find($user, $seatId, $locale);
    }
}
