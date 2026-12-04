<?php

declare(strict_types=1);

namespace App\Management;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ManagementParticipants
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(
        public array $event,
        public array $items,
        public string $calculatedAt,
        public array $pagination,
    ) {}
}
