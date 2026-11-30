<?php

declare(strict_types=1);

namespace App\Payment\Entity;

use App\Event\Type\BigIntIntType;
use App\Registration\Entity\Registration;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Immutable original price of one seat inside one payment attempt.
 *
 * The seat list is fixed when the attempt is stored. A price edit in Bitrix or
 * a later composition change never rewrites this row, so refunds and partial
 * cancellations keep using the amount that was actually offered and charged.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment_breakdown')]
#[ORM\UniqueConstraint(name: 'uniq_payment_breakdown_seat', columns: ['payment_id', 'registration_id'])]
#[ORM\Index(name: 'idx_payment_breakdown_registration', columns: ['registration_id'])]
class PaymentBreakdown
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: Payment::class, inversedBy: 'breakdown')]
        #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'CASCADE')]
        private Payment $payment,
        #[ORM\ManyToOne(targetEntity: Registration::class)]
        #[ORM\JoinColumn(name: 'registration_id', nullable: false, onDelete: 'RESTRICT', foreignKeyName: 'fk_payment_breakdown_seat')]
        private Registration $registration,
        #[ORM\Column(name: 'price_amount_minor', type: BigIntIntType::NAME)]
        private int $priceAmountMinor,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getRegistration(): Registration
    {
        return $this->registration;
    }

    public function getPriceAmountMinor(): int
    {
        return $this->priceAmountMinor;
    }
}
