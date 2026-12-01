<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Payment;
use App\Registration\Entity\RegistrationGroup;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ChangeGroupPaymentComposition
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    /** Вызывается под блокировкой мероприятия внутри транзакции отмены, без flush и внешних вызовов. */
    public function change(RegistrationGroup $group, \DateTimeImmutable $at): void
    {
        if (!$this->manager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Изменение оплачиваемого состава требует транзакции отмены.');
        }

        // Группа могла попасть в identity map до ожидания блокировки события.
        $this->manager->refresh($group);
        $group->changePaymentComposition();
        $offers = $this->manager->getRepository(Payment::class)->findBy(['group' => $group, 'offered' => true]);
        foreach ($offers as $offer) {
            $this->manager->refresh($offer);
            $offer->releaseOffer($at);
        }
    }
}
