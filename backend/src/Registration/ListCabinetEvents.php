<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\DTO\Input\CabinetEventsInputDTO;
use App\Registration\DTO\Output\CabinetEventsResponseOutputDTO;
use App\Registration\Repository\MyRegistrationRepository;

final readonly class ListCabinetEvents
{
    public function __construct(private MyRegistrationRepository $seats, private ReadRegistrationActions $actions)
    {
    }

    public function list(Participant $user, CabinetEventsInputDTO $query, string $locale): CabinetEventsResponseOutputDTO
    {
        $page = (int) $query->page;
        $pageSize = (int) $query->pageSize;
        $rows = $this->seats->cabinetPage($user, (string) $query->period, $locale, $pageSize, ($page - 1) * $pageSize);

        return CabinetEventsResponseOutputDTO::fromRows($this->actions->enrich($rows), $page, $pageSize, $user->email);
    }
}
