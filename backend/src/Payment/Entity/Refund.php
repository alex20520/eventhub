<?php

declare(strict_types=1);

namespace App\Payment\Entity;

use App\Event\Type\BigIntIntType;
use App\Payment\PaymentStatus;
use App\Payment\RefundReason;
use App\Payment\RefundScope;
use App\Payment\RefundStatus;
use App\Registration\Entity\Registration;
use App\Registration\Type\DateTimeImmutableMicroType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Долговечное намерение одного возврата.
 *
 * Строка сохраняется до внешнего POST и хранит всё, что нужно повтору,
 * перезапуску процесса и позднему сопоставлению: основание, долю платежа,
 * устойчивый ключ доли, снимок суммы и времени списания, ключ идемпотентности
 * и точные байты будущего POST. Поэтому два возврата одинаковой суммы
 * различаются по ключу доли, а не по сумме.
 *
 * Ключ доли строится из основания и места в пределах одного платежа: место
 * входит в уникальный индекс `uniq_refund_share`, поэтому повтор и конкуренция
 * не создают второй возврат по той же доле. Внешний `refund.id` хранится
 * отдельно и тоже уникален, чтобы позднее уведомление сопоставлялось по нему.
 *
 * Отправка возврата, восстановление неизвестного ответа и применение
 * подтверждённых результатов выполняются отдельными задачами и здесь не
 * реализуются: изменяются только собственные факты этой операции.
 */
#[ORM\Entity]
#[ORM\Table(name: 'refund')]
#[ORM\UniqueConstraint(name: 'uniq_refund_share', columns: ['payment_id', 'share_key'])]
#[ORM\UniqueConstraint(name: 'uniq_refund_idempotency_key', columns: ['idempotency_key'])]
#[ORM\UniqueConstraint(name: 'uniq_refund_gateway_id', columns: ['gateway_refund_id'], options: ['where' => '(gateway_refund_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_refund_payment_status', columns: ['payment_id', 'status'])]
#[ORM\Index(name: 'idx_refund_registration', columns: ['registration_id'])]
class Refund
{
    #[ORM\Column(name: 'status', length: 20, enumType: RefundStatus::class)]
    private RefundStatus $status = RefundStatus::Reserved;

    #[ORM\Column(name: 'gateway_refund_id', length: 64, nullable: true)]
    private ?string $gatewayRefundId = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $updatedAt;

    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: Payment::class)]
        #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT', foreignKeyName: 'fk_refund_payment')]
        private Payment $payment,
        #[ORM\ManyToOne(targetEntity: Registration::class)]
        #[ORM\JoinColumn(name: 'registration_id', nullable: true, onDelete: 'RESTRICT', foreignKeyName: 'fk_refund_registration')]
        private ?Registration $registration,
        #[ORM\Column(name: 'scope', length: 10, enumType: RefundScope::class)]
        private RefundScope $scope,
        #[ORM\Column(name: 'reason', length: 40, enumType: RefundReason::class)]
        private RefundReason $reason,
        #[ORM\Column(name: 'share_key', length: 200)]
        private string $shareKey,
        #[ORM\Column(name: 'amount_minor', type: BigIntIntType::NAME)]
        private int $amountMinor,
        #[ORM\Column(length: 3)]
        private string $currency,
        #[ORM\Column(name: 'captured_at', type: DateTimeImmutableMicroType::NAME, precision: 6)]
        private \DateTimeImmutable $capturedAt,
        #[ORM\Column(name: 'idempotency_key', length: 64)]
        private string $idempotencyKey,
        #[ORM\Column(name: 'request_body', type: Types::BINARY)]
        private string $requestBody,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->updatedAt = $createdAt;
    }

    /**
     * Сохраняет намерение возврата по уже списанному платежу.
     *
     * Валюта и время списания берутся из попытки, а не передаются вызывающим:
     * снимок не может разойтись с фактическим списанием. Сумма проверяется
     * только на положительность; ограничение суммой платежа и долей места
     * выполняет сценарий под блокировкой платежа.
     */
    public static function reserve(
        string $id,
        Payment $payment,
        ?Registration $registration,
        RefundReason $reason,
        int $amountMinor,
        string $idempotencyKey,
        string $requestBody,
        \DateTimeImmutable $createdAt,
    ): self {
        $capturedAt = $payment->getCapturedAt();
        if (PaymentStatus::Succeeded !== $payment->getStatus() || null === $capturedAt || null === $payment->getGatewayPaymentId()) {
            throw new \LogicException('Возврат возможен только по списанному платежу с известным внешним ID.');
        }
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('Сумма возврата больше нуля.');
        }
        $actualScope = null === $registration ? RefundScope::Payment : RefundScope::Seat;
        if ($reason->scope() !== $actualScope) {
            throw new \InvalidArgumentException('Основание возврата и доля платежа не совпадают.');
        }
        if ('' === $idempotencyKey || strlen($idempotencyKey) > 64) {
            throw new \InvalidArgumentException('Ключ идемпотентности возврата — от одного до 64 символов.');
        }
        if ('' === $requestBody) {
            throw new \InvalidArgumentException('Точное тело POST возврата не может быть пустым.');
        }

        return new self(
            $id,
            $payment,
            $registration,
            $reason->scope(),
            $reason,
            self::shareKey($reason, $registration?->getId()),
            $amountMinor,
            $payment->getCurrency(),
            $capturedAt,
            $idempotencyKey,
            $requestBody,
            $createdAt,
        );
    }

    /**
     * Устойчивый ключ бизнес-доли в пределах одного платежа.
     *
     * Ключ зависит только от основания и места, поэтому одинаковые суммы разных
     * мест и разные основания одного места различаются, а повтор той же доли
     * находит сохранённое намерение.
     */
    public static function shareKey(RefundReason $reason, ?string $registrationId): string
    {
        return $reason->value.':'.($registrationId ?? 'payment');
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getRegistration(): ?Registration
    {
        return $this->registration;
    }

    public function getScope(): RefundScope
    {
        return $this->scope;
    }

    public function getReason(): RefundReason
    {
        return $this->reason;
    }

    public function getShareKey(): string
    {
        return $this->shareKey;
    }

    public function getAmountMinor(): int
    {
        return $this->amountMinor;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getCapturedAt(): \DateTimeImmutable
    {
        return $this->capturedAt;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getRequestBody(): string
    {
        return $this->requestBody;
    }

    public function getStatus(): RefundStatus
    {
        return $this->status;
    }

    public function markOutcomeUnknown(\DateTimeImmutable $at): void
    {
        if (RefundStatus::Reserved !== $this->status && RefundStatus::Uncertain !== $this->status) {
            throw new \LogicException('A finished refund is not reopened by a repeated request.');
        }

        $this->status = RefundStatus::Uncertain;
        $this->updatedAt = $at;
    }

    /**
     * Двигает очередь, чтобы упавшая строка не занимала её начало всегда.
     */
    public function markRecoveryChecked(\DateTimeImmutable $at): void
    {
        $this->updatedAt = $at;
    }

    public function linkGatewayRefundId(string $gatewayRefundId, \DateTimeImmutable $at): void
    {
        $this->assertGatewayRefundId($gatewayRefundId);
        if (null !== $this->gatewayRefundId && !hash_equals($this->gatewayRefundId, $gatewayRefundId)) {
            throw new \LogicException('The refund is already linked to another gateway refund.');
        }
        if (RefundStatus::Reserved === $this->status) {
            $this->status = RefundStatus::Uncertain;
        }
        $this->gatewayRefundId = $gatewayRefundId;
        $this->updatedAt = $at;
    }

    public function recordGatewaySucceeded(string $gatewayRefundId, \DateTimeImmutable $at): void
    {
        $this->assertGatewayRefundId($gatewayRefundId);
        if (RefundStatus::Failed === $this->status) {
            throw new \LogicException('A refund that the gateway finally refused needs a review, not a silent completion.');
        }
        if (null !== $this->gatewayRefundId && !hash_equals($this->gatewayRefundId, $gatewayRefundId)) {
            throw new \LogicException('The refund is already linked to another gateway refund.');
        }

        $this->gatewayRefundId = $gatewayRefundId;
        $this->status = RefundStatus::Succeeded;
        $this->updatedAt = $at;
    }

    private function assertGatewayRefundId(string $gatewayRefundId): void
    {
        if (1 !== preg_match('/\A[\x21-\x7E]{1,64}\z/', $gatewayRefundId)) {
            throw new \InvalidArgumentException('A gateway refund id is one to 64 printable characters.');
        }
    }

    public function getGatewayRefundId(): ?string
    {
        return $this->gatewayRefundId;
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
