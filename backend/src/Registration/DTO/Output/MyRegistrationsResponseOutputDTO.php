<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Ответ списка мест личного кабинета. Страница и `totalItems` относятся к одной
 * выборке: обе величины посчитаны по одному снимку прав и периода.
 */
#[OA\Schema(required: ['items', 'pagination'])]
final readonly class MyRegistrationsResponseOutputDTO
{
    /** @param list<MyRegistrationItemOutputDTO> $items */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: MyRegistrationItemOutputDTO::class, name: 'MyRegistrationItem')))]
        public array $items,
        #[OA\Property(ref: new Model(type: MyRegistrationsPaginationOutputDTO::class, name: 'MyRegistrationsPagination'))]
        public MyRegistrationsPaginationOutputDTO $pagination,
    ) {
    }

    /**
     * Строка выборки приходит даже при пустой странице: `total_items` считается
     * отдельно от `LEFT JOIN LATERAL`, поэтому выдача за пределами списка
     * сохраняет общее число.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function fromRows(array $rows, int $page, int $pageSize): self
    {
        $items = [];
        foreach ($rows as $row) {
            if (null !== $row['registration_id']) {
                $items[] = MyRegistrationItemOutputDTO::fromRow($row);
            }
        }

        return new self(
            $items,
            new MyRegistrationsPaginationOutputDTO($page, $pageSize, (int) ($rows[0]['total_items'] ?? 0)),
        );
    }
}
