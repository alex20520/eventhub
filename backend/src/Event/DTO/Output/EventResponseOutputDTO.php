<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['schemaVersion', 'event'])]
final readonly class EventResponseOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: EventOutputDTO::class, name: 'EventView'))]
        public EventOutputDTO $event,
        public int $schemaVersion = 1,
    ) {
    }
}
