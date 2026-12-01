<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\DTO\Output\MyRegistrationResponseOutputDTO;
use App\Registration\Repository\MyRegistrationRepository;

/**
 * Детали одного места личного кабинета. Право даёт подтверждённый email участника
 * или авторство группы; административная роль выдачу не расширяет.
 *
 * Неверная форма идентификатора отсекается до запроса в базу: PostgreSQL ожидает
 * uuid, и текстовый идентификатор другого вида дал бы ошибку приведения вместо
 * одинакового для чужих, неизвестных и некорректных мест ответа 404.
 */
final readonly class GetMyRegistration
{
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private MyRegistrationRepository $seats,
        private RegistrationAccess $access,
        private ReadCancellationFinancialState $financial,
    ) {
    }

    public function find(Participant $user, string $registrationId, string $locale): ?MyRegistrationResponseOutputDTO
    {
        if (1 !== preg_match(self::UUID, $registrationId)) {
            return null;
        }
        $seat = $this->seats->findSeat($registrationId);
        // Общая политика доступа: подтверждённый email участника или авторство
        // группы. Административная роль личные права не расширяет.
        if (null === $seat || !$this->access->canViewSeat($user, $seat)) {
            return null;
        }
        $row = $this->seats->details($user, $registrationId, $locale);

        return null === $row ? null : MyRegistrationResponseOutputDTO::fromRow($this->financial->enrich([$row])[0]);
    }
}
