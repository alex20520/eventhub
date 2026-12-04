<?php

declare(strict_types=1);

namespace App\Management;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ManagementEvents
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(public array $items, public array $pagination) {}
}
