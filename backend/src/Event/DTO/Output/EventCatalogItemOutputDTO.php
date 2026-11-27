<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Event\Documentation\EventPriceProperty;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sourceId', 'title', 'description', 'city', 'topic', 'startsAt', 'endsAt', 'timezone', 'amountMinor', 'currency', 'availability'])]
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
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventClassificationOutputDTO::class, name: 'EventClassification')), new OA\Schema(type: 'null')])]
        public ?EventClassificationOutputDTO $city,
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventClassificationOutputDTO::class, name: 'EventClassification')), new OA\Schema(type: 'null')])]
        public ?EventClassificationOutputDTO $topic,
        #[OA\Property(format: 'date-time')]
        public ?string $endsAt,
    ) {
    }
}
