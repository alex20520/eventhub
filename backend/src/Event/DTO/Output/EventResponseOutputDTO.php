<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['schemaVersion', 'event'], additionalProperties: false)]
final readonly class EventResponseOutputDTO
{
    // У опубликованного ответа свойство не инициализируется: маркер должен отсутствовать в JSON.
    #[OA\Property(type: 'string', enum: ['unpublished'], default: 'unpublished')]
    public string $status;

    public function __construct(
        #[OA\Property(ref: new Model(type: EventOutputDTO::class, name: 'EventView'))]
        public EventOutputDTO $event,
        #[OA\Property(enum: [1])]
        public int $schemaVersion = 1,
        bool $unpublished = false,
    ) {
        if ($unpublished) {
            $this->status = 'unpublished';
        }
    }
}
