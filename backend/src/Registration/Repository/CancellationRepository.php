<?php

declare(strict_types=1);

namespace App\Registration\Repository;

use App\Registration\Entity\RegistrationCancellation;
use Doctrine\ORM\EntityManagerInterface;

/** Чтение сохранённой отмены места для повтора команды. */
final readonly class CancellationRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function findForSeat(string $registrationId): ?RegistrationCancellation
    {
        return $this->entityManager->createQuery(
            'SELECT cancellation
             FROM '.RegistrationCancellation::class.' cancellation
             WHERE IDENTITY(cancellation.registration) = :registrationId',
        )
            ->setParameter('registrationId', $registrationId)
            ->getOneOrNullResult();
    }

    public function lockRequestKey(string $ownerId, string $key): void
    {
        // Разные события имеют разные блокировки строк. Общий ключ пользователя
        // сериализуется отдельно, чтобы конфликт не становился ошибкой UNIQUE.
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            [json_encode(['cancelRegistration', $ownerId, $key], JSON_THROW_ON_ERROR)],
        );
    }
}
