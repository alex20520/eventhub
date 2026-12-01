<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\DTO\Input\MyRegistrationsInputDTO;
use App\Registration\DTO\Output\MyRegistrationsResponseOutputDTO;
use App\Registration\Repository\MyRegistrationRepository;

/**
 * Список мест личного кабинета. Доступ даёт подтверждённый email участника или
 * авторство группы, поэтому административная роль не расширяет выдачу.
 *
 * Язык названия приходит только из обязательного сегмента пути и передаётся
 * явно: query-параметр локаль не задаёт.
 */
final readonly class ListMyRegistrations
{
    public function __construct(private MyRegistrationRepository $seats, private ReadCancellationFinancialState $financial)
    {
    }

    public function list(Participant $user, MyRegistrationsInputDTO $query, string $locale): MyRegistrationsResponseOutputDTO
    {
        // page и page_size ограничены 2147483647, поэтому смещение укладывается
        // в 64-битное целое: 2147483646 * 2147483647 < 2^63 - 1.
        $offset = ($query->page() - 1) * $query->pageSize();
        $rows = $this->seats->page($user, $query->period(), $locale, $query->pageSize(), $offset);

        return MyRegistrationsResponseOutputDTO::fromRows($this->financial->enrich($rows), $query->page(), $query->pageSize());
    }
}
