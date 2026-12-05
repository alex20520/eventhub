<?php

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Repository\OrganizerAssignmentRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EmployeeFeatureAccess
{
    public function __construct(
        private OrganizerAssignmentRepository $assignments,
        #[Autowire(env: 'bool:EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED')]
        private bool $enabled = false,
    ) {}

    public function isAvailable(?Participant $user, string $eventId): bool
    {
        return EmployeeFeatureAccessDecision::Allowed === $this->decide($user, $eventId);
    }

    public function decide(?Participant $user, string $eventId): EmployeeFeatureAccessDecision
    {
        if (null === $user) {
            return EmployeeFeatureAccessDecision::Unauthorized;
        }
        if (!$this->enabled) {
            return EmployeeFeatureAccessDecision::Unavailable;
        }
        $roles = $user->getRoles();
        $admin = in_array('ROLE_ADMIN', $roles, true);
        if (!in_array('ROLE_EMPLOYEE', $roles, true) || (!$admin && !in_array('ROLE_ORGANIZER', $roles, true))) {
            return EmployeeFeatureAccessDecision::Denied;
        }

        return match ($this->assignments->canReadEvent($eventId, $admin ? null : $user->id)) {
            true => EmployeeFeatureAccessDecision::Allowed,
            false => EmployeeFeatureAccessDecision::Denied,
            null => EmployeeFeatureAccessDecision::EventNotFound,
        };
    }
}
