<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Единый адаптер к контракту выданного платёжного шлюза.
 *
 * Выполняет HTTP-запрос, передаёт данные Basic-аутентификации и ключ
 * идемпотентности, проверяет ответ. Локальное состояние оплаты определяет
 * вызывающий код, который хранит попытку и обрабатывает ожидание, неизвестный
 * исход или отказ. Тело запроса передаётся готовым и не пересобирается:
 * повтор воспроизводит исходный POST побайтно.
 *
 * Ответ создания и результат чтения по известному ID проверяются одинаково:
 * идентификатор, сумма, валюта, метаданные и ссылка должны соответствовать
 * сохранённой попытке. Ответ 4xx не доказывает, что прежний POST не создал
 * платёж или что уже известный платёж исчез.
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
     * @param array<string, string> $expectedMetadata сохранённые метаданные запроса, которые должен подтвердить ответ
     *
     * @throws GatewayOutcomeUnknown    если запрос мог создать платёж, но его исход неизвестен
     * @throws GatewayHttpRejection     если шлюз вернул 4xx; отсутствие платежа этим не доказано
     * @throws GatewayProtocolViolation если ответ противоречит сохранённой попытке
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
            // Шлюз мог сохранить платёж до ответа 5xx.
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.'.');
        }
        if ($status >= 400) {
            // Ответы 401/409/429 и другие 4xx не доказывают, что прежний POST
            // с этим ключом не создал платёж. Попытка сохраняется для
            // последующего повтора с исходными ключом и телом.
            throw new GatewayHttpRejection($status, 'The gateway answered HTTP '.$status.' to the payment request.');
        }
        if ($status < 200 || $status >= 300) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.'.');
        }

        return $this->paymentFromResponse($content, $expectedAmountMinor, $expectedCurrency, $expectedMetadata);
    }

    /**
     * Читает платёж по внешнему ID, уже сохранённому в попытке.
     *
     * Ответ проверяется так же, как при создании: он должен соответствовать
     * сохранённому снимку попытки. Чужой или некорректный платёж считается
     * нарушением протокола, а не новым локальным фактом. Ответ 4xx не доказывает
     * исчезновение платежа: вызывающий код сохраняет известные данные
     * и фиксирует противоречие для диагностики.
     *
     * @param array<string, string> $expectedMetadata сохранённые метаданные запроса, которые должен подтвердить ответ
     *
     * @throws GatewayOutcomeUnknown    если чтение не дало пригодного для обработки ответа
     * @throws GatewayHttpRejection     если шлюз вернул 4xx
     * @throws GatewayProtocolViolation если ответ противоречит сохранённой попытке
     */
    public function get(
        string $gatewayPaymentId,
        int $expectedAmountMinor,
        string $expectedCurrency,
        array $expectedMetadata,
    ): GatewayPayment {
        if (1 !== preg_match('/\A[\x21-\x7E]{1,64}\z/', $gatewayPaymentId)) {
            throw new GatewayProtocolViolation('The stored gateway payment id cannot be requested.');
        }
        $timeout = max(0.5, (float) $this->timeoutSeconds);

        try {
            $response = $this->client->request('GET', rtrim($this->url, '/').'/v1/payments/'.rawurlencode($gatewayPaymentId), [
                'auth_basic' => $this->shopId.':'.$this->secret,
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'timeout' => $timeout,
                'max_duration' => $timeout * 2,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $error) {
            throw new GatewayOutcomeUnknown('The gateway read did not produce a usable answer: '.$error->getMessage(), 0, $error);
        }

        if ($status >= 500) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.' to the payment read.');
        }
        if ($status >= 400) {
            throw new GatewayHttpRejection($status, 'The gateway answered HTTP '.$status.' to the payment read.');
        }
        if ($status < 200 || $status >= 300) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.' to the payment read.');
        }

        return $this->paymentFromResponse($content, $expectedAmountMinor, $expectedCurrency, $expectedMetadata);
    }

    /**
     * @throws GatewayOutcomeUnknown
     * @throws GatewayHttpRejection
     * @throws GatewayProtocolViolation
     */
    public function createRefund(
        string $idempotencyKey,
        string $requestBody,
        string $expectedGatewayPaymentId,
        int $expectedAmountMinor,
        string $expectedCurrency,
    ): GatewayRefund {
        $timeout = max(0.5, (float) $this->timeoutSeconds);

        try {
            $response = $this->client->request('POST', rtrim($this->url, '/').'/v1/refunds', [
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
            throw new GatewayOutcomeUnknown('The refund request did not produce a usable answer: '.$error->getMessage(), 0, $error);
        }

        if ($status >= 500) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.' to the refund request.');
        }
        if ($status >= 400) {
            throw new GatewayHttpRejection($status, 'The gateway answered HTTP '.$status.' to the refund request.');
        }
        if ($status < 200 || $status >= 300) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.' to the refund request.');
        }

        return $this->refundFromResponse($content, $expectedGatewayPaymentId, $expectedAmountMinor, $expectedCurrency);
    }

    /**
     * @throws GatewayOutcomeUnknown
     * @throws GatewayHttpRejection
     * @throws GatewayProtocolViolation
     */
    public function getRefund(
        string $gatewayRefundId,
        string $expectedGatewayPaymentId,
        int $expectedAmountMinor,
        string $expectedCurrency,
    ): GatewayRefund {
        if (1 !== preg_match('/\A[\x21-\x7E]{1,64}\z/', $gatewayRefundId)) {
            throw new GatewayProtocolViolation('The stored gateway refund id cannot be requested.');
        }
        $timeout = max(0.5, (float) $this->timeoutSeconds);

        try {
            $response = $this->client->request('GET', rtrim($this->url, '/').'/v1/refunds/'.rawurlencode($gatewayRefundId), [
                'auth_basic' => $this->shopId.':'.$this->secret,
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'timeout' => $timeout,
                'max_duration' => $timeout * 2,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $error) {
            throw new GatewayOutcomeUnknown('The refund read did not produce a usable answer: '.$error->getMessage(), 0, $error);
        }

        if ($status >= 500) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.' to the refund read.');
        }
        if ($status >= 400) {
            throw new GatewayHttpRejection($status, 'The gateway answered HTTP '.$status.' to the refund read.');
        }
        if ($status < 200 || $status >= 300) {
            throw new GatewayOutcomeUnknown('The gateway answered HTTP '.$status.' to the refund read.');
        }

        $refund = $this->refundFromResponse($content, $expectedGatewayPaymentId, $expectedAmountMinor, $expectedCurrency);
        if (!hash_equals($gatewayRefundId, $refund->id)) {
            throw new GatewayProtocolViolation('The gateway answered with another refund id.');
        }

        return $refund;
    }

    private function refundFromResponse(
        string $content,
        string $expectedGatewayPaymentId,
        int $expectedAmountMinor,
        string $expectedCurrency,
    ): GatewayRefund {
        try {
            $document = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new GatewayOutcomeUnknown('The gateway answered with an unreadable refund document.', 0, $error);
        }
        if (!$document instanceof \stdClass) {
            throw new GatewayOutcomeUnknown('The gateway refund answer is not a JSON object.');
        }

        $id = $document->id ?? null;
        if (!is_string($id) || 1 !== preg_match('/\A[\x21-\x7E]{1,64}\z/', $id)) {
            throw new GatewayProtocolViolation('The gateway refund id is missing or invalid.');
        }
        $paymentId = $document->payment_id ?? null;
        if (!is_string($paymentId) || !hash_equals($expectedGatewayPaymentId, $paymentId)) {
            throw new GatewayProtocolViolation('The gateway refund payment id does not match the stored payment.');
        }
        $refundStatus = $document->status ?? null;
        if (GatewayRefund::STATUS_SUCCEEDED !== $refundStatus) {
            throw new GatewayProtocolViolation('The gateway refund status is unknown.');
        }

        $amount = $document->amount ?? null;
        if (!$amount instanceof \stdClass || !is_string($amount->value ?? null) || !is_string($amount->currency ?? null)) {
            throw new GatewayProtocolViolation('The gateway refund amount is missing.');
        }
        $amountMinor = GatewayAmount::minor($amount->value);
        if ($amountMinor !== $expectedAmountMinor || $amount->currency !== $expectedCurrency) {
            throw new GatewayProtocolViolation('The gateway refund amount does not match the stored intent.');
        }

        return new GatewayRefund($id, $paymentId, $refundStatus, $amountMinor, $amount->currency);
    }

    /** @param array<string, string> $expectedMetadata */
    private function paymentFromResponse(
        string $content,
        int $expectedAmountMinor,
        string $expectedCurrency,
        array $expectedMetadata,
    ): GatewayPayment {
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
     * Для успеха требует явное время списания и разбирает его общим парсером.
     * Ответ создания и уведомление используют одинаковые правила времени.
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
