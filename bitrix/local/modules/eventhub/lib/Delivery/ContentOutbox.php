<?php

declare(strict_types=1);

namespace EventHub\Delivery;

final class ContentOutbox
{
    public function enqueue(string $sourceId): void
    {
        $this->enqueueMany([$sourceId]);
    }

    /**
     * @param list<string> $sourceIds
     */
    public function enqueueMany(array $sourceIds): void
    {
        if ($sourceIds === []) {
            return;
        }

        $rows = [];
        foreach ($sourceIds as $sourceId) {
            $rows[] = ['SOURCE_ID' => $sourceId];
        }

        // One atomic INSERT; false switches auto-increment tables to sequential queries.
        $result = ContentOutboxTable::addMulti($rows, true);
        if (!$result->isSuccess()) {
            throw new \RuntimeException(
                'Cannot enqueue content update: '.implode('; ', $result->getErrorMessages()),
            );
        }
    }
}
