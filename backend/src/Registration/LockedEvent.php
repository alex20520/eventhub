<?php

declare(strict_types=1);

namespace App\Registration;

use App\Event\SyncStatus;

final readonly class LockedEvent
{
    public function __construct(
        public string $sourceId,
        public string $title,
        public bool $published,
        public ?\DateTimeImmutable $registrationOpensAt,
        public \DateTimeImmutable $startsAt,
        public int $capacity,
        public ?int $priceAmountMinor,
        public ?string $priceCurrency,
        public string $syncStatus,
        public \DateTimeImmutable $now,
        public string $timezone = 'Europe/Moscow',
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row, \DateTimeImmutable $at): self
    {
        return new self(
            (string) $row['source_id'],
            (string) $row['title'],
            in_array($row['published'], [true, 1, '1', 't'], true),
            null === $row['registration_opens_at'] ? null : new \DateTimeImmutable($row['registration_opens_at']),
            new \DateTimeImmutable($row['starts_at']),
            (int) $row['capacity'],
            null === $row['price_amount_minor'] ? null : (int) $row['price_amount_minor'],
            $row['price_currency'],
            (string) $row['sync_status'],
            $at,
            (string) $row['timezone'],
        );
    }

    public function hasCapacityConflict(int $occupied): bool
    {
        return SyncStatus::CAPACITY_CONFLICT === $this->syncStatus || $occupied > $this->capacity;
    }

    public function availableSeats(int $occupied): int
    {
        return $this->hasCapacityConflict($occupied) ? 0 : max(0, $this->capacity - $occupied);
    }

    public function isFree(): bool
    {
        return null === $this->priceAmountMinor || 0 === $this->priceAmountMinor;
    }
}
