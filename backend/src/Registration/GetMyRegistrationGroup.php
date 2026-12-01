<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\DTO\Output\MyRegistrationGroupResponseOutputDTO;
use App\Registration\Repository\MyRegistrationRepository;

/**
 * Детали группы личного кабинета. Полный состав доступен только автору группы
 * по фактическому `created_by`; участие в отдельном месте этой группы (email)
 * права на состав не даёт, а административная роль выдачу не расширяет.
 *
 * Неверная форма идентификатора отсекается до запроса в базу: PostgreSQL ожидает
 * uuid, и текстовый идентификатор другого вида дал бы ошибку приведения вместо
 * одинакового для чужих, неизвестных и некорректных групп ответа 404.
 */
final readonly class GetMyRegistrationGroup
{
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private MyRegistrationRepository $groups,
        private RegistrationAccess $access,
        private ReadCancellationFinancialState $financial,
    ) {
    }

    public function find(Participant $user, string $groupId, string $locale): ?MyRegistrationGroupResponseOutputDTO
    {
        if (1 !== preg_match(self::UUID, $groupId)) {
            return null;
        }
        $group = $this->groups->findGroup($groupId);
        // Общая политика доступа: полную группу видит только её автор.
        if (null === $group || !$this->access->canViewGroup($user, $group)) {
            return null;
        }
        $rows = $this->groups->groupDetails($user, $groupId, $locale);

        return [] === $rows ? null : MyRegistrationGroupResponseOutputDTO::fromRows($this->financial->enrich($rows));
    }
}
