<?php

declare(strict_types=1);

namespace App\Registration\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Параметры списка мест личного кабинета. Числовые границы совпадают с каталогом
 * событий: только скалярные десятичные целые 1–2147483647. Пустые, массивные и
 * выходящие за диапазон значения отклоняются валидацией до чтения из базы.
 *
 * Языка среди query-параметров нет: его задаёт только обязательный сегмент пути.
 */
final readonly class MyRegistrationsInputDTO
{
    public const int DEFAULT_PAGE_SIZE = 20;
    public const string PERIOD_CURRENT = 'current';
    public const string PERIOD_PAST = 'past';
    public const string PERIOD_ALL = 'all';
    public const array PERIODS = [self::PERIOD_CURRENT, self::PERIOD_PAST, self::PERIOD_ALL];

    public function __construct(
        #[OA\Property(type: 'string', pattern: '^[0-9]+$', default: '1')]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\NotBlank(),
            new Assert\Regex('/\A[0-9]+\z/'),
            new Assert\Range(min: 1, max: 2147483647),
        ])]
        public mixed $page = '1',
        #[SerializedName('page_size')]
        #[OA\Property(type: 'string', pattern: '^[0-9]+$', default: '20')]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\NotBlank(),
            new Assert\Regex('/\A[0-9]+\z/'),
            new Assert\Range(min: 1, max: 2147483647),
        ])]
        public mixed $pageSize = '20',
        #[OA\Property(type: 'string', enum: self::PERIODS, default: self::PERIOD_CURRENT)]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\Choice(choices: self::PERIODS),
        ])]
        public mixed $period = self::PERIOD_CURRENT,
    ) {
    }

    public function page(): int
    {
        return (int) $this->page;
    }

    public function pageSize(): int
    {
        return (int) $this->pageSize;
    }

    public function period(): string
    {
        return (string) $this->period;
    }
}
