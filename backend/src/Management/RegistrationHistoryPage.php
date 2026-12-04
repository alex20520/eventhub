<?php

declare(strict_types=1);

namespace App\Management;

use App\Registration\DTO\Output\MyRegistrationItemOutputDTO;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RegistrationHistoryPage
{
    /** @param list<array<string, mixed>> $timeline
     *  @param array{page: int, pageSize: int, totalItems: int} $pagination
     */
    public function __construct(
        public MyRegistrationItemOutputDTO $registration,
        public array $timeline,
        public array $pagination,
    ) {}
}
