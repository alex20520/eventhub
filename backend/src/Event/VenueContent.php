<?php

declare(strict_types=1);

namespace App\Event;

/** Immutable venue data shared between the Bitrix adapter, import and projections. */
final readonly class VenueContent
{
    public function __construct(
        public string $sourceId,
        public int $sourceVersion,
        public string $name,
        public string $cityCode,
        public ?string $address,
        public ?string $timezone,
        public ?string $nameEn = null,
        public ?string $addressEn = null,
        public bool $nameEnProvided = true,
        public bool $addressEnProvided = true,
    ) {
    }
}
