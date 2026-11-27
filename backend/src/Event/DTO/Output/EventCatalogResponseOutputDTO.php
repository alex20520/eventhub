<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['items', 'pagination', 'filters'])]
final readonly class EventCatalogResponseOutputDTO
{
    /** @param list<EventCatalogItemOutputDTO> $items */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: EventCatalogItemOutputDTO::class, name: 'EventCatalogItem')))]
        public array $items,
        #[OA\Property(ref: new Model(type: EventCatalogPaginationOutputDTO::class, name: 'EventCatalogPagination'))]
        public EventCatalogPaginationOutputDTO $pagination,
        #[OA\Property(ref: new Model(type: EventCatalogFiltersOutputDTO::class, name: 'EventCatalogFilters'))]
        public EventCatalogFiltersOutputDTO $filters,
    ) {
    }
}
