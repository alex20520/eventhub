<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The single adapter to the supplied gateway contract.
 *
 * It owns the HTTP call, the Basic credentials, the idempotency header and the
 * validation of the answer. It deliberately does not decide local payment
 * state: the caller keeps the attempt and interprets pending/unknown/refused
 * answers. The exact request body is passed in and never rebuilt here, so a
 * retry is byte-for-byte the original POST.
 *
 * An answer is accepted only when its id, amount, currency, metadata and link
 * still belong to the stored attempt. A 4xx answer is reported as rejection but
 * is never treated as proof that an earlier POST did not commit.
 */
final readonly class GatewayClient
{
    private const int MAX_REDIRECT_URL_LENGTH = 2048;

    public function __construct(
        private HttpClientInterface $client,
        #[Autowire(env: 'PAYMENT_GATEWAY_URL')]
        private string $url,
        #[Autowire(env: 'PAYMENT_GATEWAY_SHOP_ID')]
        private string $shopId,
        #[Autowire(env: 'PAYMENT_GATEWAY_SECRET')]
        private string $secret,
        #[Autowire(env: 'PAYMENT_GATEWAY_TIMEOUT')]
        private string $timeoutSeconds,
    ) {
    }

    /**
     * @param array<string, string> $expectedMetadata saved request metadata the answer must confirm
     *
     * @throws GatewayOutcomeUnknown    when the request may have created a payment
     * @throws GatewayHttpRejection     when the gateway answered 4xx; absence is not proven
     * @throws GatewayProtocolViolation when the answer contradicts the attempt
     */
    public function create(
        string $idempotencyKey,
        string $requestBody,
        int $expectedAmountMinor,
        string $expectedCurrency,
        array $expectedMetadata,
    ): GatewayPayment {
        $timeout = max(0.5, (float) $this->timeoutSeconds);

        try {
            $response = $this->client->request('POST', rtrim($this->url, '/').'/v1/payments', [
                'auth_basic' => $this->shopId.':'.$this->secret,
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Idempotency-Key' => $idempotencyKey,
                ],
                'body' => $requestBody,
                'timeout' => $timeout,
                'max_duration' => $timeout * 2,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $error) {
            throw new GatewayOutcomeUnknown('The gateway request did not produce a usable answer: '.$error->getMessage(), 0, $error);
        }

        if ($status >= 500) {
            // A 5xx may arrive after the gateway committed the payment.
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.'.');
        }
        if ($status >= 400) {
            // 401/409/429 and other 4xx answers do not prove that an earlier
            // POST with the stored key did not commit. The caller keeps the
            // attempt and replays the exact stored key and body later.
            throw new GatewayHttpRejection($status, 'The gateway answered HTTP '.$status.' to the payment request.');
        }
        if ($status < 200 || $status >= 300) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.'.');
        }

        try {
            $document = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new GatewayOutcomeUnknown('The gateway answered with an unreadable document.', 0, $error);
        }
        if (!$document instanceof \stdClass) {
            throw new GatewayOutcomeUnknown('The gateway answer is not a JSON object.');
        }

        $id = $document->id ?? null;
        if (!is_string($id) || 1 !== preg_match('/\A[\x21-\x7E]{1,64}\z/', $id)) {
            throw new GatewayProtocolViolation('The gateway payment id is missing or invalid.');
        }
        $gatewayStatus = $document->status ?? null;
        if (!in_array($gatewayStatus, ['pending', 'succeeded', 'canceled'], true)) {
            throw new GatewayProtocolViolation('The gateway payment status is unknown.');
        }

        $amount = $document->amount ?? null;
        if (!$amount instanceof \stdClass || !is_string($amount->value ?? null) || !is_string($amount->currency ?? null)) {
            throw new GatewayProtocolViolation('The gateway amount is missing.');
        }
        $amountMinor = GatewayAmount::minor($amount->value);
        if ($amountMinor !== $expectedAmountMinor || $amount->currency !== $expectedCurrency) {
            throw new GatewayProtocolViolation('The gateway amount does not match the stored attempt snapshot.');
        }
        self::assertMetadata($document, $expectedMetadata);

        $redirectUrl = self::redirectUrl($document, $gatewayStatus);
        $capturedAt = self::capturedAt($document, $gatewayStatus);
        $cancellation = $document->cancellation_details ?? null;
        $cancellationReason = $cancellation instanceof \stdClass ? ($cancellation->reason ?? null) : null;

        return new GatewayPayment(
            id: $id,
            status: $gatewayStatus,
            amountMinor: $amountMinor,
            currency: $amount->currency,
            redirectUrl: $redirectUrl,
            capturedAt: $capturedAt,
            failureCode: 'canceled' === $gatewayStatus ? 'gateway_canceled' : '',
            failureMessage: is_string($cancellationReason) ? $cancellationReason : '',
            expired: 'canceled' === $gatewayStatus && 'expired_on_confirmation' === $cancellationReason,
        );
    }

    /** @param array<string, string> $expected */
    private static function assertMetadata(\stdClass $document, array $expected): void
    {
        $metadata = $document->metadata ?? null;
        if (!$metadata instanceof \stdClass) {
            throw new GatewayProtocolViolation('The gateway metadata is missing.');
        }
        foreach ($expected as $name => $value) {
            $actual = $metadata->{$name} ?? null;
            if (!is_string($actual) || $actual !== $value) {
                throw new GatewayProtocolViolation('The gateway metadata field '.$name.' does not match the stored attempt.');
            }
        }
    }

    private static function redirectUrl(\stdClass $document, string $gatewayStatus): ?string
    {
        $confirmation = $document->confirmation ?? null;
        $url = $confirmation instanceof \stdClass ? ($confirmation->confirmation_url ?? null) : null;
        if (null === $url) {
            if ('pending' === $gatewayStatus) {
                throw new GatewayProtocolViolation('A pending gateway payment has no confirmation link.');
            }

            return null;
        }
        if (!is_string($url)
            || strlen($url) > self::MAX_REDIRECT_URL_LENGTH
            || 1 === preg_match('/[\x00-\x20\x7F]/', $url)
        ) {
            throw new GatewayProtocolViolation('The gateway confirmation link is not a bounded absolute URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || '' === (string) ($parts['host'] ?? '')
        ) {
            throw new GatewayProtocolViolation('The gateway confirmation link is not an absolute http(s) URL.');
        }

        return $url;
    }

    /**
     * Requires an explicit capture time on a success and parses it with the
     * shared wire parser, so a notification and a creation answer agree on the
     * accepted instants.
     */
    private static function capturedAt(\stdClass $document, string $gatewayStatus): ?\DateTimeImmutable
    {
        $capturedAt = $document->captured_at ?? null;
        if (null === $capturedAt) {
            if ('succeeded' === $gatewayStatus) {
                throw new GatewayProtocolViolation('A succeeded gateway payment has no capture time.');
            }

            return null;
        }
        if (!is_string($capturedAt)) {
            throw new GatewayProtocolViolation('The gateway capture time is not a string.');
        }

        return GatewayInstant::parse($capturedAt);
    }
}
