<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ContentNotification
{
    public function __construct(
        #[Assert\IdenticalTo(1)]
        public int $schemaVersion,
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        public string $eventId,
        #[Assert\Regex('/\A[1-9][0-9]{0,99}\z/')]
        #[Assert\NotBlank]
        public string $sourceId,
    ) {}
}
