<?php

declare(strict_types=1);

namespace App\Event;

/** Batch import outcome counts reported by the sync command. */
final readonly class SyncResult
{
    private function __construct(
        public int $applied,
        public int $stale,
        public int $invalid,
    ) {
    }

    public static function empty(): self
    {
        return new self(0, 0, 0);
    }

    public function add(string $outcome): self
    {
        return new self(
            applied: $this->applied + (ImportEvent::APPLIED === $outcome ? 1 : 0),
            stale: $this->stale + (ImportEvent::STALE === $outcome ? 1 : 0),
            invalid: $this->invalid + (ImportEvent::INVALID === $outcome ? 1 : 0),
        );
    }

    public function merge(self $other): self
    {
        return new self(
            $this->applied + $other->applied,
            $this->stale + $other->stale,
            $this->invalid + $other->invalid,
        );
    }

    public function total(): int
    {
        return $this->applied + $this->stale + $this->invalid;
    }
}
