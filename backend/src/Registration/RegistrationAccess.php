<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\EmailAddress;
use App\Identity\Participant;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;

/**
 * Общая политика доступа к местам личного кабинета.
 *
 * Право на место даёт подтверждённый normalized email участника или авторство
 * группы: место коллеги, оформленное до его первого входа (participant_id = null),
 * остаётся для него доступным, а автор продолжает видеть созданную группу.
 * participant_id намеренно не является источником права — он остаётся null
 * у мест, оформленных до появления аккаунта.
 *
 * Роли администратора и организатора личный доступ не расширяют: маршруты /me
 * остаются личным кабинетом, а не общим реестром записей. Шире личного чтения
 * только право отмены — см. canCancelSeat().
 */
final readonly class RegistrationAccess
{
    public function isParticipant(Participant $user, Registration $seat): bool
    {
        return EmailAddress::normalize($seat->getNormalizedEmail()) === EmailAddress::normalize($user->email);
    }

    public function isGroupAuthor(Participant $user, RegistrationGroup $group): bool
    {
        return $group->getCreatedBy() === $user->id;
    }

    public function canViewSeat(Participant $user, Registration $seat): bool
    {
        return $this->isParticipant($user, $seat) || $this->isGroupAuthor($user, $seat->getGroup());
    }

    public function canViewGroup(Participant $user, RegistrationGroup $group): bool
    {
        return $this->isGroupAuthor($user, $group);
    }

    /**
     * Право отмены места: участие, авторство группы или административная роль.
     *
     * Роль организатора и назначение организатором права не дают: нужен
     * собственный подтверждённый email или авторство группы.
     */
    public function canCancelSeat(Participant $user, Registration $seat): bool
    {
        return $this->canViewSeat($user, $seat) || $this->isAdministrator($user);
    }

    private function isAdministrator(Participant $user): bool
    {
        return in_array('ROLE_ADMIN', $user->getRoles(), true);
    }
}
