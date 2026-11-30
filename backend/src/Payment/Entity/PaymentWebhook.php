<?php

declare(strict_types=1);

namespace App\Payment\Entity;

use App\Payment\PaymentWebhookEventType;
use App\Payment\PaymentWebhookStatus;
use App\Registration\Type\DateTimeImmutableMicroType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Durable inbox row for one signed gateway notification.
 *
 * The exact raw body and the gateway notification id are stored before any
 * lookup, so a duplicate is rejected by the unique notification id and an
 * early notification (arriving before the local attempt knows its external id)
 * survives without a payment association. The association is filled later; a
 * notification about a refund is matched by `gateway_refund_id`, not by amount
 * alone.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment_webhook')]
#[ORM\UniqueConstraint(name: 'uniq_payment_webhook_event', columns: ['gateway_event_id'])]
#[ORM\Index(name: 'idx_payment_webhook_payment', columns: ['payment_id', 'received_at'])]
#[ORM\Index(name: 'idx_payment_webhook_gateway_payment', columns: ['gateway_payment_id'])]
#[ORM\Index(name: 'idx_payment_webhook_refund', columns: ['gateway_refund_id'])]
class PaymentWebhook
{
    #[ORM\Column(name: 'processing_status', length: 20, enumType: PaymentWebhookStatus::class)]
    private PaymentWebhookStatus $processingStatus = PaymentWebhookStatus::Received;

    #[ORM\Column(name: 'result', length: 500, nullable: true)]
    private ?string $result = null;

    #[ORM\Column(name: 'last_error', type: Types::TEXT, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'processed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(name: 'deferred_at', type: DateTimeImmutableMicroType::NAME, precision: 6, nullable: true)]
    private ?\DateTimeImmutable $deferredAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\Column(name: 'event_type', length: 30, enumType: PaymentWebhookEventType::class)]
        private PaymentWebhookEventType $eventType,
        #[ORM\Column(name: 'gateway_event_id', length: 64)]
        private string $gatewayEventId,
        #[ORM\Column(name: 'gateway_payment_id', length: 64)]
        private string $gatewayPaymentId,
        #[ORM\Column(name: 'gateway_refund_id', length: 64, nullable: true)]
        private ?string $gatewayRefundId,
        #[ORM\Column(name: 'payload_hash', length: 64, options: ['fixed' => true])]
        private string $payloadHash,
        #[ORM\Column(name: 'raw_body', type: Types::BINARY)]
        private string $rawBody,
        #[ORM\Column(name: 'received_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $receivedAt,
        #[ORM\ManyToOne(targetEntity: Payment::class)]
        #[ORM\JoinColumn(name: 'payment_id', nullable: true, onDelete: 'RESTRICT')]
        private ?Payment $payment = null,
    ) {
    }

    /**
     * Associates an early notification with the attempt stored later.
     *
     * The gateway payment id is the only matching key used here; the amount and
     * currency are verified before the money transition, not by this inbox row.
     */
    public function associatePayment(Payment $payment): void
    {
        if (null !== $this->payment && $this->payment->getId() !== $payment->getId()) {
            throw new \LogicException('The notification is already associated with another payment.');
        }

        $this->payment = $payment;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEventType(): PaymentWebhookEventType
    {
        return $this->eventType;
    }

    public function getGatewayEventId(): string
    {
        return $this->gatewayEventId;
    }

    public function getGatewayPaymentId(): string
    {
        return $this->gatewayPaymentId;
    }

    public function getGatewayRefundId(): ?string
    {
        return $this->gatewayRefundId;
    }

    public function getPayloadHash(): string
    {
        return $this->payloadHash;
    }

    public function getRawBody(): string
    {
        return $this->rawBody;
    }

    public function getProcessingStatus(): PaymentWebhookStatus
    {
        return $this->processingStatus;
    }

    public function getResult(): ?string
    {
        return $this->result;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getProcessedAt(): ?\DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function getPayment(): ?Payment
    {
        return $this->payment;
    }
}
