<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

final readonly class EventVenueOutputDTO
{
    public function __construct(public string $name, public ?string $address) {}
}
