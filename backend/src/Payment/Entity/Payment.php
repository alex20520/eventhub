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

    #[ORM\Column(name: 'redirect_url', length: 2048, nullable: true)]
    private ?string $redirectUrl = null;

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

    /**
     * Records that the POST left EventHub without a usable answer.
     *
     * The stored key and body stay untouched: recovery replays them instead of
     * starting an independent charge.
     */
    public function recordUncertainOutcome(\DateTimeImmutable $at): void
    {
        if (PaymentStatus::Created !== $this->status) {
            throw new \LogicException('Only an attempt without an external outcome can become uncertain.');
        }

        $this->status = PaymentStatus::Uncertain;
        $this->updatedAt = $at;
    }

    /**
     * Отмечает проверку попытки фоновым процессом восстановления.
     *
     * Меняется только служебное время проверки. Внешний ID, время списания,
     * окончательный статус, исходные сроки, места и сведения для разбора
     * сохраняются. Обновление позволяет очереди проходить дальше попыток
     * с повторяющимся ожиданием или неизменным состоянием review.
     */
    public function markRecoveryChecked(\DateTimeImmutable $at): void
    {
        $this->updatedAt = $at;
    }

    /** Stops offering this attempt without changing its gateway facts. */
    public function releaseOffer(\DateTimeImmutable $at): void
    {
        $this->offered = false;
        $this->updatedAt = $at;
    }

    /**
     * Stores a pending gateway payment and the link a payer may follow.
     *
     * The same external payment may be reported by a replay of the stored POST
     * from another request, so an identical gateway id is accepted. A different
     * id would mean two charges for one attempt and is rejected instead of
     * overwriting the known payment.
     */
    public function recordGatewayPending(string $gatewayPaymentId, string $redirectUrl, \DateTimeImmutable $at): void
    {
        $this->linkGatewayPayment($gatewayPaymentId);
        if (!in_array($this->status, [PaymentStatus::Created, PaymentStatus::Uncertain, PaymentStatus::Pending], true)) {
            throw new \LogicException('Only an attempt without a final outcome can become pending.');
        }

        $this->status = PaymentStatus::Pending;
        $this->redirectUrl = $redirectUrl;
        $this->failureCode = null;
        $this->failureMessage = null;
        $this->failedAt = null;
        $this->updatedAt = $at;
    }

    /**
     * Stores a success reported by the gateway creation call.
     *
     * This is only the external fact: accounting the single group success and
     * confirming seats belong to the signed-notification and result-application
     * steps. `accounted_at` therefore stays null here.
     */
    public function recordGatewaySucceeded(
        string $gatewayPaymentId,
        ?string $redirectUrl,
        ?\DateTimeImmutable $capturedAt,
        \DateTimeImmutable $at,
    ): void {
        $this->linkGatewayPayment($gatewayPaymentId);
        if (PaymentStatus::Failed === $this->status || PaymentStatus::Expired === $this->status) {
            throw new \LogicException('A final refusal cannot become a success.');
        }

        $this->status = PaymentStatus::Succeeded;
        $this->redirectUrl = $redirectUrl ?? $this->redirectUrl;
        $this->capturedAt = $capturedAt ?? $this->capturedAt;
        $this->succeededAt ??= $at;
        $this->failureCode = null;
        $this->failureMessage = null;
        $this->failedAt = null;
        $this->updatedAt = $at;
    }

    /**
     * Stores a definite cancellation fact of this attempt.
     *
     * A pending attempt may be canceled by the gateway; a captured success may
     * not be downgraded by a repeated answer. The stored key and body stay
     * untouched for diagnostics, but the attempt is no longer offered, so a
     * deliberate new attempt can be started within the original hold.
     */
    public function recordGatewayDeclined(
        ?string $gatewayPaymentId,
        string $failureCode,
        string $failureMessage,
        bool $expired,
        \DateTimeImmutable $at,
    ): void {
        if (null !== $gatewayPaymentId) {
            $this->linkGatewayPayment($gatewayPaymentId);
        }
        if (PaymentStatus::Succeeded === $this->status) {
            throw new \LogicException('A captured success cannot be declined by a repeated answer.');
        }

        $this->status = $expired ? PaymentStatus::Expired : PaymentStatus::Failed;
        $this->failedAt = $at;
        $this->failureCode = mb_substr($failureCode, 0, 64);
        $this->failureMessage = mb_substr($failureMessage, 0, 500);
        $this->offered = false;
        $this->redirectUrl = null;
        $this->updatedAt = $at;
    }

    /**
     * Stores a capture reported by an authenticated signed notification.
     *
     * The instant is the gateway's own capture time with its fractional second
     * precision kept exactly, and it is never confused with the moment the
     * notification is processed. It replaces nothing: a stored instant of this
     * same gateway payment is a fact of that payment, so a contradicting report
     * is refused instead of being merged into an invented value (choosing the
     * earliest charge belongs to the competing-attempt rules, not here).
     * Counting the group's single success and confirming seats are separate
     * decisions of the application step.
     */
    public function applySignedSuccess(
        string $gatewayPaymentId,
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $receivedAt,
        \DateTimeImmutable $at,
    ): void {
        $this->linkGatewayPayment($gatewayPaymentId);
        if (null !== $this->capturedAt && !self::sameInstant($this->capturedAt, $capturedAt)) {
            // Never rewrite the capture of one gateway payment; the caller
            // diagnoses the contradiction before reaching this point.
            throw new \LogicException('A contradicting capture instant cannot replace the stored one.');
        }

        $this->status = PaymentStatus::Succeeded;
        $this->capturedAt = $capturedAt;
        $this->webhookReceivedAt ??= $receivedAt;
        $this->succeededAt ??= $at;
        $this->failureCode = null;
        $this->failureMessage = null;
        $this->failedAt = null;
        $this->updatedAt = $at;
    }

    /**
     * Whether the stored capture instant is exactly this one.
     *
     * The comparison is by instant only, so the same moment written in another
     * timezone is equal, while a microsecond difference is not.
     */
    public function capturedAtIs(\DateTimeImmutable $capturedAt): bool
    {
        return null !== $this->capturedAt && self::sameInstant($this->capturedAt, $capturedAt);
    }

    /**
     * Marks this attempt as the single success counted for its group.
     *
     * The unique partial index on `accounted_at` is the database guard: two
     * attempts of one group can never both be accounted. Accounting also stops
     * offering the attempt, because a counted payment needs no link.
     */
    public function markAccounted(\DateTimeImmutable $at): void
    {
        if (PaymentStatus::Succeeded !== $this->status) {
            throw new \LogicException('Only a captured success can be accounted.');
        }
        if (null !== $this->accountedAt) {
            throw new \LogicException('The attempt is already accounted.');
        }

        $this->accountedAt = $at;
        $this->offered = false;
        $this->updatedAt = $at;
    }

    /**
     * Stores a final refused/cancelled fact reported by a signed notification.
     *
     * Only the attempt is closed: the original hold of the group and its seats
     * are untouched, so a deliberate new attempt may begin while that hold is
     * still live. A captured success is never downgraded by a late refusal, and
     * the caller checks that before reaching this method.
     */
    public function applySignedDecline(
        string $gatewayPaymentId,
        string $failureCode,
        string $failureMessage,
        \DateTimeImmutable $receivedAt,
        \DateTimeImmutable $at,
    ): void {
        $this->recordGatewayDeclined($gatewayPaymentId, $failureCode, $failureMessage, false, $at);
        $this->webhookReceivedAt ??= $receivedAt;
    }

    /**
     * Keeps an unambiguous diagnostic trail for an outcome that cannot be
     * trusted automatically. The first reason wins; later recovery may add a
     * resolution without erasing it.
     */
    public function openReview(string $reason, \DateTimeImmutable $at): void
    {
        if (PaymentReviewStatus::NotRequired !== $this->reviewStatus) {
            return;
        }

        $this->reviewStatus = PaymentReviewStatus::Open;
        $this->reviewReason = mb_substr($reason, 0, 500);
        $this->updatedAt = $at;
    }

    /**
     * Возврат, назначенный позже по другому месту той же суммы, снова открывает
     * follow-up; `open` и решение человека этим не перезаписываются.
     */
    public function requireRefundFollowUp(string $reason, \DateTimeImmutable $at): void
    {
        if (!in_array($this->reviewStatus, [PaymentReviewStatus::NotRequired, PaymentReviewStatus::RefundPending, PaymentReviewStatus::ResolvedRefunded], true)) {
            return;
        }

        if (PaymentReviewStatus::ResolvedRefunded === $this->reviewStatus) {
            $this->reviewResolution = null;
            $this->reviewResolvedAt = null;
        }
        $this->reviewStatus = PaymentReviewStatus::RefundPending;
        $this->reviewReason = mb_substr($reason, 0, 500);
        $this->updatedAt = $at;
    }

    public function resolveRefunds(string $resolution, \DateTimeImmutable $at): void
    {
        if (!in_array($this->reviewStatus, [PaymentReviewStatus::NotRequired, PaymentReviewStatus::RefundPending, PaymentReviewStatus::ResolvedRefunded], true)) {
            return;
        }

        $this->reviewStatus = PaymentReviewStatus::ResolvedRefunded;
        $this->reviewResolution = mb_substr($resolution, 0, 500);
        $this->reviewResolvedAt = $at;
        $this->updatedAt = $at;
    }

    private function linkGatewayPayment(string $gatewayPaymentId): void
    {
        if ('' === $gatewayPaymentId || strlen($gatewayPaymentId) > 64) {
            throw new \InvalidArgumentException('A gateway payment id is one to 64 characters.');
        }
        if (null !== $this->gatewayPaymentId && !hash_equals($this->gatewayPaymentId, $gatewayPaymentId)) {
            throw new \LogicException('The attempt is already linked to another gateway payment.');
        }

        $this->gatewayPaymentId = $gatewayPaymentId;
    }

    /** Two capture facts are the same moment when they agree in UTC to the microsecond. */
    private static function sameInstant(\DateTimeImmutable $left, \DateTimeImmutable $right): bool
    {
        $utc = new \DateTimeZone('UTC');

        return $left->setTimezone($utc)->format('Y-m-d H:i:s.u') === $right->setTimezone($utc)->format('Y-m-d H:i:s.u');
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

    public function getRedirectUrl(): ?string
    {
        return $this->redirectUrl;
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
