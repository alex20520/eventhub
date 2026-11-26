<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Event\Documentation\EventPriceProperty;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sourceId', 'title', 'description', 'startsAt', 'timezone', 'amountMinor', 'currency', 'availability'])]
final readonly class EventCatalogItemOutputDTO
{
    public function __construct(
        public string $sourceId,
        public string $title,
        public string $description,
        #[OA\Property(format: 'date-time')]
        public string $startsAt,
        public string $timezone,
        #[EventPriceProperty]
        public int|string $amountMinor,
        #[OA\Property(pattern: '^[A-Z]{3}$')]
        public ?string $currency,
        #[OA\Property(ref: new Model(type: EventAvailabilityOutputDTO::class, name: 'EventAvailability'))]
        public EventAvailabilityOutputDTO $availability,
    ) {
    }
}
