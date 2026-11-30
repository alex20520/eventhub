<?php

declare(strict_types=1);

namespace App\Payment\Entity;

use App\Event\Type\BigIntIntType;
use App\Payment\PaymentReviewStatus;
use App\Payment\PaymentStatus;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\Type\DateTimeImmutableMicroType;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One payment attempt for a whole registration group.
 *
 * The row is saved before the gateway POST and keeps everything a retry or a
 * late notification needs: the composition version, the stable attempt number,
 * the original hold deadline, the exact per-seat price snapshot, the exact
 * POST bytes and the idempotency key. Later attempts never rewrite it; only
 * this attempt's own gateway and accounting facts change.
 *
 * The state is split on purpose:
 * - `status` is what is known about the gateway payment (`created` means the
 *   POST was not sent yet, `uncertain` means the answer is unknown);
 * - `offered` says whether checkout may hand this attempt out; the database
 *   keeps at most one offered attempt per group and composition version;
 * - `accounted_at` marks the single success counted for the group; the
 *   database keeps at most one accounted success per group.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment')]
#[ORM\UniqueConstraint(name: 'uniq_payment_attempt_number', columns: ['group_id', 'attempt_number'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_offered_version', columns: ['group_id', 'payment_version'], options: ['where' => 'offered'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_accounted_group', columns: ['group_id'], options: ['where' => '(accounted_at IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_idempotency_key', columns: ['idempotency_key'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_gateway_id', columns: ['gateway_payment_id'])]
#[ORM\Index(name: 'idx_payment_group_created', columns: ['group_id', 'created_at'])]
#[ORM\Index(name: 'idx_payment_status_updated', columns: ['status', 'updated_at'])]
class Payment
{
    #[ORM\Column(name: 'status', length: 20, enumType: PaymentStatus::class)]
    private PaymentStatus $status = PaymentStatus::Created;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $offered = true;

    #[ORM\Column(name: 'gateway_payment_id', length: 64, nullable: true)]
    private ?string $gatewayPaymentId = null;

    #[ORM\Column(name: 'captured_at', type: DateTimeImmutableMicroType::NAME, precision: 6, nullable: true)]
    private ?\DateTimeImmutable $capturedAt = null;

    #[ORM\Column(name: 'webhook_received_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $webhookReceivedAt = null;

    #[ORM\Column(name: 'succeeded_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $succeededAt = null;

    #[ORM\Column(name: 'failed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $failedAt = null;

    #[ORM\Column(name: 'failure_code', length: 64, nullable: true)]
    private ?string $failureCode = null;

    #[ORM\Column(name: 'failure_message', length: 500, nullable: true)]
    private ?string $failureMessage = null;

    #[ORM\Column(name: 'accounted_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $accountedAt = null;

    #[ORM\Column(name: 'review_status', length: 30, enumType: PaymentReviewStatus::class)]
    private PaymentReviewStatus $reviewStatus = PaymentReviewStatus::NotRequired;

    #[ORM\Column(name: 'review_reason', length: 500, nullable: true)]
    private ?string $reviewReason = null;

    #[ORM\Column(name: 'review_resolution', length: 500, nullable: true)]
    private ?string $reviewResolution = null;

    #[ORM\Column(name: 'review_resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reviewResolvedAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, PaymentBreakdown> */
    #[ORM\OneToMany(targetEntity: PaymentBreakdown::class, mappedBy: 'payment', cascade: ['persist'])]
    private Collection $breakdown;

    /**
     * @param list<array{id: string, registration: Registration, amountMinor: int}> $seats
     */
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: RegistrationGroup::class)]
        #[ORM\JoinColumn(name: 'group_id', nullable: false, onDelete: 'RESTRICT')]
        private RegistrationGroup $group,
        #[ORM\Column(name: 'payment_version', type: Types::INTEGER)]
        private int $paymentVersion,
        #[ORM\Column(name: 'attempt_number', type: Types::INTEGER)]
        private int $attemptNumber,
        #[ORM\Column(name: 'hold_expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $holdExpiresAt,
        #[ORM\Column(name: 'amount_minor', type: BigIntIntType::NAME)]
        private int $amountMinor,
        #[ORM\Column(length: 3)]
        private string $currency,
        #[ORM\Column(name: 'idempotency_key', length: 64)]
        private string $idempotencyKey,
        #[ORM\Column(name: 'request_body', type: Types::BINARY)]
        private string $requestBody,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $createdAt,
        array $seats,
    ) {
        $this->breakdown = new ArrayCollection();
        $this->updatedAt = $createdAt;
        foreach ($seats as $seat) {
            $this->breakdown->add(new PaymentBreakdown($seat['id'], $this, $seat['registration'], $seat['amountMinor']));
        }
    }

    /**
     * Stores a new offered attempt with the exact amount of its seat snapshot.
     *
     * The amount is always derived from the seat lines, never passed in, so the
     * stored total cannot drift from the immutable per-seat breakdown.
     *
     * @param list<array{id: string, registration: Registration, amountMinor: int}> $seats
     */
    public static function offer(
        string $id,
        RegistrationGroup $group,
        int $paymentVersion,
        int $attemptNumber,
        \DateTimeImmutable $holdExpiresAt,
        string $currency,
        string $idempotencyKey,
        string $requestBody,
        array $seats,
        \DateTimeImmutable $createdAt,
    ): self {
        if ($paymentVersion < 1) {
            throw new \InvalidArgumentException('A payment composition version starts at one.');
        }
        if ($attemptNumber < 1) {
            throw new \InvalidArgumentException('A payment attempt number starts at one.');
        }
        if (3 !== strlen($currency) || $currency !== strtoupper($currency)) {
            throw new \InvalidArgumentException('A payment currency is a three-letter uppercase code.');
        }
        if ('' === $idempotencyKey || strlen($idempotencyKey) > 64) {
            throw new \InvalidArgumentException('The gateway idempotency key is one to 64 characters.');
        }
        if ([] === $seats) {
            throw new \InvalidArgumentException('A paid attempt contains at least one seat.');
        }

        $amountMinor = 0;
        foreach ($seats as $seat) {
            if ($seat['amountMinor'] < 0) {
                throw new \InvalidArgumentException('A seat price snapshot cannot be negative.');
            }
            if ($amountMinor > PHP_INT_MAX - $seat['amountMinor']) {
                throw new \InvalidArgumentException('The attempt amount exceeds the supported integer range.');
            }
            $amountMinor += $seat['amountMinor'];
        }
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('A paid attempt amount is greater than zero.');
        }

        return new self(
            $id,
            $group,
            $paymentVersion,
            $attemptNumber,
            $holdExpiresAt,
            $amountMinor,
            $currency,
            $idempotencyKey,
            $requestBody,
            $createdAt,
            $seats,
        );
    }

    /** Stops offering this attempt without changing its gateway facts. */
    public function releaseOffer(\DateTimeImmutable $at): void
    {
        $this->offered = false;
        $this->updatedAt = $at;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getGroup(): RegistrationGroup
    {
        return $this->group;
    }

    public function getPaymentVersion(): int
    {
        return $this->paymentVersion;
    }

    public function getAttemptNumber(): int
    {
        return $this->attemptNumber;
    }

    public function getHoldExpiresAt(): \DateTimeImmutable
    {
        return $this->holdExpiresAt;
    }

    public function getAmountMinor(): int
    {
        return $this->amountMinor;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getRequestBody(): string
    {
        return $this->requestBody;
    }

    public function getStatus(): PaymentStatus
    {
        return $this->status;
    }

    public function isOffered(): bool
    {
        return $this->offered;
    }

    /** @return list<PaymentBreakdown> */
    public function getBreakdown(): array
    {
        return $this->breakdown->toArray();
    }

    public function getGatewayPaymentId(): ?string
    {
        return $this->gatewayPaymentId;
    }

    public function getCapturedAt(): ?\DateTimeImmutable
    {
        return $this->capturedAt;
    }

    public function getWebhookReceivedAt(): ?\DateTimeImmutable
    {
        return $this->webhookReceivedAt;
    }

    public function getSucceededAt(): ?\DateTimeImmutable
    {
        return $this->succeededAt;
    }

    public function getFailedAt(): ?\DateTimeImmutable
    {
        return $this->failedAt;
    }

    public function getFailureCode(): ?string
    {
        return $this->failureCode;
    }

    public function getFailureMessage(): ?string
    {
        return $this->failureMessage;
    }

    public function getAccountedAt(): ?\DateTimeImmutable
    {
        return $this->accountedAt;
    }

    public function getReviewStatus(): PaymentReviewStatus
    {
        return $this->reviewStatus;
    }

    public function getReviewReason(): ?string
    {
        return $this->reviewReason;
    }

    public function getReviewResolution(): ?string
    {
        return $this->reviewResolution;
    }

    public function getReviewResolvedAt(): ?\DateTimeImmutable
    {
        return $this->reviewResolvedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
