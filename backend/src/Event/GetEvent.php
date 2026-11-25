<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\Repository\LiveEventRepository;

final readonly class GetEvent
{
    public function __construct(
        private LiveEventRepository $events,
    ) {
    }

    public function get(string $sourceId): ?EventContent
    {
        return $this->events->find($sourceId);
    }
}
