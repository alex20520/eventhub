<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\Repository\EventRepository;
use App\Identity\Repository\OrganizerAssignmentRepository;

final readonly class GetEvent
{
    public function __construct(
        private EventRepository $events,
        private OrganizerAssignmentRepository $organizerAssignments,
    ) {
    }

    public function get(string $sourceId): ?EventContent
    {
        $content = $this->events->findBySourceId($sourceId);
        if (null === $content) {
            return null;
        }

        // The assignment lives in Identity; compose it onto the content snapshot.
        $assignment = $this->organizerAssignments->findByEventId($content->sourceId);

        return $content->withOrganizerId(null === $assignment ? null : $assignment->getOrganizerSourceId());
    }
}
