<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['items', 'pagination', 'groups', 'counts', 'profile'])]
final readonly class CabinetEventsResponseOutputDTO
{
    /** @param list<MyRegistrationItemOutputDTO> $items */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: MyRegistrationItemOutputDTO::class, name: 'MyRegistrationItem')))]
        public array $items,
        #[OA\Property(ref: new Model(type: MyRegistrationsPaginationOutputDTO::class, name: 'MyRegistrationsPagination'))]
        public MyRegistrationsPaginationOutputDTO $pagination,
        #[OA\Property(description: 'Полный состав авторских групп на странице, включая места из других периодов. Группы из одного места не включаются.', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'array', items: new OA\Items(ref: new Model(type: MyRegistrationItemOutputDTO::class, name: 'MyRegistrationItem'))))]
        public \stdClass $groups,
        #[OA\Property(ref: new Model(type: CabinetEventCountsOutputDTO::class, name: 'CabinetEventCounts'))]
        public CabinetEventCountsOutputDTO $counts,
        #[OA\Property(ref: new Model(type: CabinetProfileOutputDTO::class, name: 'CabinetProfile'))]
        public CabinetProfileOutputDTO $profile,
    ) {
    }

    /** @param list<array<string, mixed>> $rows */
    public static function fromRows(array $rows, int $page, int $pageSize, string $email): self
    {
        $items = [];
        $groups = [];
        foreach ($rows as $row) {
            if (null === $row['registration_id']) {
                continue;
            }
            $seat = MyRegistrationItemOutputDTO::fromRow($row);
            if ($seat->registrationId === $row['card_registration_id']) {
                $items[] = $seat;
            }
            if ($seat->isGroupAuthor) {
                $groups[$seat->groupId][] = $seat;
            }
        }

        return new self(
            $items,
            new MyRegistrationsPaginationOutputDTO($page, $pageSize, (int) $rows[0]['total_items']),
            (object) array_filter($groups, static fn (array $members): bool => count($members) > 1),
            new CabinetEventCountsOutputDTO((int) $rows[0]['current_count'], (int) $rows[0]['past_count'], (int) $rows[0]['cancelled_count']),
            new CabinetProfileOutputDTO($email, $rows[0]['profile_name']),
        );
    }
}
