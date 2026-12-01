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
}
