<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\Repository\EventRepository;

final readonly class GetEvent
{
    public function __construct(private EventRepository $events)
    {
    }

    public function get(string $sourceId): ?EventContent
    {
        return $this->events->findBySourceId($sourceId);
    }
}
