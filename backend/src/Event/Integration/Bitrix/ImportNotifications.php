<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

use App\Event\SyncEvents;

final readonly class ImportNotifications
{
    public function __construct(private ImportJobQueue $queue, private SyncEvents $sync) {}

    public function workOne(): bool
    {
        $job = $this->queue->claim();
        if (false === $job) {
            return false;
        }

        try {
            $result = $this->sync->syncOne($job['source_id']);
            if (0 !== $result->invalid) {
                throw new \UnexpectedValueException('Invalid event snapshot');
            }
        } catch (\Throwable $exception) {
            $this->queue->retry($job['event_id'], (int) $job['attempts'], get_debug_type($exception));

            return true;
        }

        $this->queue->complete($job['event_id'], (int) $job['attempts']);

        return true;
    }
}
