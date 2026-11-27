<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['cities', 'topics'])]
final readonly class EventCatalogFiltersOutputDTO
{
    /** @param list<EventClassificationOutputDTO> $cities @param list<EventClassificationOutputDTO> $topics */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: EventClassificationOutputDTO::class, name: 'EventClassification')))]
        public array $cities,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: EventClassificationOutputDTO::class, name: 'EventClassification')))]
        public array $topics,
    ) {
    }
}
