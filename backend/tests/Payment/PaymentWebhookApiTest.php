<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Task 1.3 only: accepting signed gateway notifications into the durable inbox.
 *
 * The callback is not a product operation, so it has no OpenAPI schema and the
 * answer is asserted directly. Applying a stored notification to seats, the
 * single accounted success and refunds belong to later tasks, so every scenario
 * also asserts that the attempt, its seats and the accepted inbox rows stay as
 * they were.
 */
#[TestDox('Приём подписанных уведомлений шлюза в долговечный inbox')]
final class PaymentWebhookApiTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';

    /** The default of env(PAYMENT_GATEWAY_SECRET) in config/services.yaml. */
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $groupId;
    private string $paymentId;
    private string $gatewayPaymentId;
    private string $holdExpiresAt;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Keep the booted kernel: every delivery must pass the real signature
        // listener, the real payload resolver and one committed insert.
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);

        $this->eventId = 'pay-wh-'.bin2hex(random_bytes(5));
        $this->authorId = $this->seedUser('pay-webhook-author-'.$this->eventId.'@example.org');
        $this->seedEvent($this->eventId, ['capacity' => 10, 'priceAmountMinor' => 9900, 'priceCurrency' => 'RUB']);
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);

        $this->holdExpiresAt = (new \DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:sP');
        $seatCreatedAt = (new \DateTimeImmutable($this->holdExpiresAt))->sub(new \DateInterval('PT15M'))->format('Y-m-d H:i:sP');
        $this->db->executeStatement(
            'UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?',
            [$this->holdExpiresAt, $this->groupId],
        );

        $this->gatewayPaymentId = 'gw-wh-'.bin2hex(random_bytes(6));
        $this->paymentId = $this->seedAttempt($seatCreatedAt);
    }

    protected function tearDown(): void
    {
        // Notification ids of this scenario carry its own event id, so rows
        // without a payment association are removed as precisely as the rest.
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id LIKE ?', ['wh-'.$this->eventId.'-%']);
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM payment WHERE group_id = ?', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$this->authorId]);
        $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$this->authorId]);
        self::ensureKernelShutdown();
    }

    #[TestDox('Подписанный успех сохраняется точными байтами с хешем, внешними ID и связью с попыткой')]
    public function testSignedSuccessIsStoredWithExactBytesAndAssociation(): void
    {
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        // Pretty printing is not what the gateway sends, but the signature is
        // over these bytes: accepting it proves the raw body is verified and
        // stored without re-encoding a decoded document.
        $body = $this->notificationBody('payment.succeeded', pretty: true);
        $notificationId = $this->notificationIdOf($body);

        $this->deliver($body);

        self::assertAccepted($notificationId, false);
        $row = $this->acceptedRow($notificationId);
        self::assertSame('payment.succeeded', $row['event_type']);
        self::assertSame($this->gatewayPaymentId, $row['gateway_payment_id']);
        self::assertNull($row['gateway_refund_id']);
        self::assertSame($this->paymentId, $row['payment_id']);
        self::assertSame('received', $row['processing_status']);
        self::assertNull($row['result']);
        self::assertNull($row['last_error']);
        self::assertNull($row['processed_at']);
        self::assertSame(bin2hex($body), $row['raw_body_hex'], 'Хранятся ровно подписанные байты');
        self::assertSame(hash('sha256', $body), $row['payload_hash']);
        // The double sends members the inbox does not interpret (paid,
        // refunded_amount, confirmation, test); they must not break acceptance.
        self::assertStringContainsString('refunded_amount', $body);

        self::assertSame(1, $this->inboxCount());
        $this->assertRecordsUnchanged($payment, $seats);
    }

    #[TestDox('Отмена шлюза сохраняется для будущего решения и не меняет попытку и места')]
    public function testCanceledNotificationIsStoredWithoutChangingRecords(): void
    {
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        $body = $this->notificationBody('payment.canceled');
        $notificationId = $this->notificationIdOf($body);

        $this->deliver($body);

        self::assertAccepted($notificationId, false);
        $row = $this->acceptedRow($notificationId);
        self::assertSame('payment.canceled', $row['event_type']);
        self::assertSame($this->gatewayPaymentId, $row['gateway_payment_id']);
        self::assertSame($this->paymentId, $row['payment_id']);
        $this->assertRecordsUnchanged($payment, $seats);
    }

    #[TestDox('Точный повтор подтверждает исходную работу и не создаёт вторую строку')]
    public function testIdenticalRepeatAcknowledgesTheOriginalWork(): void
    {
        $body = $this->notificationBody();
        $notificationId = $this->notificationIdOf($body);
        $this->deliver($body);
        self::assertAccepted($notificationId, false);
        $accepted = $this->acceptedRow($notificationId);

        $this->deliver($body);

        self::assertAccepted($notificationId, true);
        self::assertSame(1, $this->inboxCount());
        $repeated = $this->acceptedRow($notificationId);
        self::assertSame($accepted['id'], $repeated['id']);
        self::assertSame($accepted['raw_body_hex'], $repeated['raw_body_hex']);
        self::assertSame($accepted['payload_hash'], $repeated['payload_hash']);
        self::assertSame($accepted['received_at'], $repeated['received_at']);
        self::assertSame('received', $repeated['processing_status']);
    }

    #[DataProvider('invalidSignatures')]
    #[TestDox('Отсутствующая или неверная подпись отклоняется до разбора тела')]
    public function testInvalidSignatureIsRejectedBeforeParsing(string $case): void
    {
        $body = $this->notificationBody();
        $overrides = $this->invalidSignatureHeaders($case, $body);
        if ('unsigned-invalid-document' === $case) {
            // A body that cannot be parsed at all. The answer must still be 401,
            // which proves authentication runs before deserialization.
            $body = '{"id":"wh-'.$this->eventId.'-broken","event":';
        }

        $this->deliver($body, $overrides);

        self::assertRejected(401, 'invalid_gateway_signature');
        self::assertSame(0, $this->inboxCount());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSignatures(): iterable
    {
        yield 'без заголовка подписи' => ['missing'];
        yield 'пустой заголовок подписи' => ['empty'];
        yield 'без префикса sha256=' => ['no-prefix'];
        yield 'верхний регистр hex' => ['uppercase'];
        yield 'подпись другого тела' => ['other-body'];
        yield 'подпись с другим секретом' => ['other-secret'];
        yield 'подпись короче 64 символов' => ['truncated'];
        yield 'нечитаемое тело без подписи' => ['unsigned-invalid-document'];
    }

    #[DataProvider('invalidDocuments')]
    #[TestDox('Подписанный, но недопустимый документ отклоняется без записей')]
    public function testInvalidDocumentIsRejectedWithoutRecords(string $case): void
    {
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        $body = $this->invalidDocumentBody($case);

        $this->deliver($body);

        self::assertRejected(422, 'invalid_payment_notification');
        self::assertSame(0, $this->inboxCount());
        $this->assertRecordsUnchanged($payment, $seats);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'неизвестный тип события' => ['unknown-event'];
        yield 'не тип notification' => ['wrong-type'];
        yield 'неизвестный статус объекта' => ['unknown-status'];
        yield 'успех без captured_at' => ['missing-captured-at'];
        yield 'относительный captured_at' => ['relative-captured-at'];
        yield 'несуществующая календарная дата' => ['invalid-captured-at-date'];
        yield 'сумма с тремя знаками' => ['amount-three-decimals'];
        yield 'отрицательная сумма' => ['amount-negative'];
        yield 'нулевая сумма' => ['amount-zero'];
        yield 'нулевой возврат по неизвестному платежу' => ['refund-zero-amount'];
        yield 'валюта строчными буквами' => ['currency-lowercase'];
        yield 'валюта из четырёх букв' => ['currency-four-letters'];
        yield 'без объекта' => ['missing-object'];
        yield 'без идентификатора уведомления' => ['missing-id'];
        yield 'возврат без payment_id' => ['refund-without-payment'];
        yield 'не JSON' => ['not-json'];
    }

    #[DataProvider('contradictions')]
    #[TestDox('Подписанное уведомление, противоречащее сохранённой попытке, отклоняется без записей')]
    public function testNotificationContradictingTheAttemptIsRejected(string $case, string $reason): void
    {
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        $body = $this->contradictingBody($case);

        $this->deliver($body);

        self::assertRejected(409, 'payment_notification_conflict');
        self::assertSame($reason, $this->errorDetails()['reason'] ?? null);
        self::assertSame(0, $this->inboxCount());
        $this->assertRecordsUnchanged($payment, $seats);
    }

    /** @return iterable<string, array{string, string}> */
    public static function contradictions(): iterable
    {
        yield 'другая сумма' => ['amount', 'amount_mismatch'];
        yield 'другая валюта' => ['currency', 'currency_mismatch'];
        yield 'неизвестная попытка' => ['unknown-attempt', 'attempt_metadata_mismatch'];
        yield 'чужая группа в metadata' => ['foreign-group', 'attempt_metadata_mismatch'];
        yield 'другая версия состава' => ['other-version', 'attempt_metadata_mismatch'];
        yield 'известен другой внешний платёж' => ['other-gateway-payment', 'gateway_payment_mismatch'];
        yield 'неизвестный статус для события' => ['status', 'event_status_mismatch'];
    }

    #[TestDox('Заголовок идентификатора уведомления обязан повторять подписанный id')]
    public function testHeaderEventIdMustMatchTheSignedBody(): void
    {
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        $body = $this->notificationBody();
        $notificationId = $this->notificationIdOf($body);

        $this->deliver($body, ['HTTP_X_GATEWAY_EVENT_ID' => $this->notificationId()]);

        self::assertRejected(409, 'payment_notification_conflict');
        self::assertSame('event_id_mismatch', $this->errorDetails()['reason'] ?? null);
        self::assertSame(0, $this->inboxCount(), 'Уведомление '.$notificationId.' не сохранено');
        $this->assertRecordsUnchanged($payment, $seats);
    }

    #[TestDox('Тот же id с другими байтами отклоняется, принятая строка не перезаписывается')]
    public function testConflictingBodyOfTheSameNotificationIsRejectedWithoutRewriting(): void
    {
        $notificationId = $this->notificationId();
        $accepted = $this->notificationBody(id: $notificationId);
        $this->deliver($accepted);
        self::assertAccepted($notificationId, false);
        $row = $this->acceptedRow($notificationId);

        // The same signed facts with different bytes: an additional member
        // changes the body while event, payment and amount stay the same.
        $conflicting = $this->notificationBody(
            id: $notificationId,
            edit: static function (array &$document): void {
                $document['object']['test_retry'] = 1;
            },
        );
        self::assertNotSame($accepted, $conflicting);
        $this->deliver($conflicting);

        self::assertRejected(409, 'payment_notification_conflict');
        self::assertSame('event_body_conflict', $this->errorDetails()['reason'] ?? null);
        self::assertSame(1, $this->inboxCount());
        $unchanged = $this->acceptedRow($notificationId);
        self::assertSame($row['raw_body_hex'], $unchanged['raw_body_hex']);
        self::assertSame($row['payload_hash'], $unchanged['payload_hash']);
        self::assertSame($row['received_at'], $unchanged['received_at']);
    }

    #[TestDox('Раннее уведомление до сохранения внешнего ID находится по metadata и остаётся на сопоставление')]
    public function testEarlyNotificationIsStoredBeforeTheGatewayIdIsKnown(): void
    {
        // The attempt was committed but the creation answer never arrived:
        // EventHub knows neither the external payment id nor its outcome.
        $this->db->executeStatement(
            "UPDATE payment SET status = 'uncertain', gateway_payment_id = NULL, redirect_url = NULL WHERE id = ?",
            [$this->paymentId],
        );
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        $body = $this->notificationBody();
        $notificationId = $this->notificationIdOf($body);

        $this->deliver($body);

        self::assertAccepted($notificationId, false);
        $row = $this->acceptedRow($notificationId);
        self::assertSame($this->paymentId, $row['payment_id'], 'Попытка найдена по подписанным metadata');
        self::assertSame($this->gatewayPaymentId, $row['gateway_payment_id']);
        self::assertSame('received', $row['processing_status']);
        self::assertSame(1, $this->inboxCount());
        // Ingestion only stores the fact: the attempt keeps waiting for its own
        // recovery and for the later application of the stored notification.
        $this->assertRecordsUnchanged($payment, $seats);
    }

    #[TestDox('Возврат хранится по точному refund.id и не выдаётся за завершённый')]
    public function testRefundNotificationIsStoredByExactRefundId(): void
    {
        $payment = $this->paymentSnapshot();
        $seats = $this->seatSnapshot();
        $firstId = $this->notificationId();
        $secondId = $this->notificationId();
        $unmatchedId = $this->notificationId();

        // Two independent refunds of one payment with equal amounts must never
        // be told apart by payment id and amount: the exact external refund id
        // is the identity of the stored row.
        $firstBody = $this->notificationBody('refund.succeeded', id: $firstId, edit: static function (array &$document): void {
            $document['object']['id'] = 'rf-'.bin2hex(random_bytes(6));
        });
        $secondBody = $this->notificationBody('refund.succeeded', id: $secondId, edit: static function (array &$document): void {
            $document['object']['id'] = 'rf-'.bin2hex(random_bytes(6));
        });
        // A refund about a payment not linked locally yet is kept without an
        // association, so a later step can match it by its refund id.
        $unmatchedBody = $this->notificationBody('refund.succeeded', id: $unmatchedId, edit: function (array &$document): void {
            $document['object']['id'] = 'rf-'.$this->eventId.'-unmatched';
            $document['object']['payment_id'] = 'gw-wh-unknown-'.$this->eventId;
        });
        $firstRefundId = $this->objectIdOf($firstBody);
        $secondRefundId = $this->objectIdOf($secondBody);

        $this->deliver($firstBody);
        self::assertAccepted($firstId, false);
        $this->deliver($secondBody);
        self::assertAccepted($secondId, false);
        $this->deliver($unmatchedBody);
        self::assertAccepted($unmatchedId, false);

        self::assertSame(3, $this->inboxCount());
        $first = $this->acceptedRow($firstId);
        self::assertSame('refund.succeeded', $first['event_type']);
        self::assertSame($firstRefundId, $first['gateway_refund_id']);
        self::assertSame($this->gatewayPaymentId, $first['gateway_payment_id']);
        self::assertSame($this->paymentId, $first['payment_id']);
        $second = $this->acceptedRow($secondId);
        self::assertSame($secondRefundId, $second['gateway_refund_id']);
        self::assertSame($this->paymentId, $second['payment_id']);
        self::assertNotSame($first['gateway_refund_id'], $second['gateway_refund_id']);
        $unmatched = $this->acceptedRow($unmatchedId);
        self::assertNull($unmatched['payment_id']);
        self::assertSame('gw-wh-unknown-'.$this->eventId, $unmatched['gateway_payment_id']);
        self::assertSame('rf-'.$this->eventId.'-unmatched', $unmatched['gateway_refund_id']);
        // A stored refund notification is not a refund: no money or seat fact
        // changed and no refund state was invented.
        $this->assertRecordsUnchanged($payment, $seats);
    }

    /**
     * @param null|\Closure(array<string, mixed>&): void $edit
     */
    private function notificationBody(
        string $event = 'payment.succeeded',
        ?\Closure $edit = null,
        bool $pretty = false,
        ?string $id = null,
    ): string {
        $document = [
            'id' => $id ?? $this->notificationId(),
            'type' => 'notification',
            'event' => $event,
            'created_at' => '2026-11-30T09:10:00.000Z',
            'object' => 'refund.succeeded' === $event ? $this->refundObject() : $this->paymentObject($event),
        ];
        if (null !== $edit) {
            $edit($document);
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($document, $flags);
    }

    private function contradictingBody(string $case): string
    {
        $unknownAttempt = $this->uuid();
        $foreignGroup = $this->uuid();
        $closure = function (array &$document) use ($case, $unknownAttempt, $foreignGroup): void {
            switch ($case) {
                case 'amount':
                    $document['object']['amount'] = ['value' => '197.99', 'currency' => 'RUB'];
                    break;
                case 'currency':
                    $document['object']['amount'] = ['value' => '198.00', 'currency' => 'USD'];
                    break;
                case 'unknown-attempt':
                    $document['object']['metadata']['payment_attempt_id'] = $unknownAttempt;
                    break;
                case 'foreign-group':
                    $document['object']['metadata']['order_id'] = $foreignGroup;
                    break;
                case 'other-version':
                    $document['object']['metadata']['payment_version'] = '2';
                    break;
                case 'other-gateway-payment':
                    $document['object']['id'] = 'gw-wh-'.$this->eventId.'-other';
                    break;
                case 'status':
                    $document['object']['status'] = 'canceled';
                    break;
                default:
                    throw new \LogicException('Unknown contradiction case '.$case.'.');
            }
        };

        return $this->notificationBody('payment.succeeded', $closure);
    }

    private function invalidDocumentBody(string $case): string
    {
        if ('not-json' === $case) {
            return '{"id":"wh-'.$this->eventId.'-broken","type":"notification",';
        }
        if ('refund-without-payment' === $case) {
            return $this->notificationBody('refund.succeeded', static function (array &$document): void {
                unset($document['object']['payment_id']);
            });
        }
        if ('refund-zero-amount' === $case) {
            // A zero refund is invalid on its own, so it must be rejected even
            // when the payment it names is not linked locally yet.
            return $this->notificationBody('refund.succeeded', static function (array &$document): void {
                $document['object']['payment_id'] = 'gw-wh-unknown-zero';
                $document['object']['amount'] = ['value' => '0.00', 'currency' => 'RUB'];
            });
        }
        $closure = function (array &$document) use ($case): void {
            switch ($case) {
                case 'unknown-event':
                    $document['event'] = 'payment.failed';
                    break;
                case 'wrong-type':
                    $document['type'] = 'event';
                    break;
                case 'unknown-status':
                    $document['object']['status'] = 'expired';
                    break;
                case 'missing-captured-at':
                    unset($document['object']['captured_at']);
                    break;
                case 'relative-captured-at':
                    $document['object']['captured_at'] = 'tomorrow';
                    break;
                case 'invalid-captured-at-date':
                    $document['object']['captured_at'] = '2026-02-30T09:05:00Z';
                    break;
                case 'amount-three-decimals':
                    $document['object']['amount']['value'] = '198.001';
                    break;
                case 'amount-negative':
                    $document['object']['amount']['value'] = '-198.00';
                    break;
                case 'amount-zero':
                    $document['object']['amount']['value'] = '0.00';
                    break;
                case 'currency-lowercase':
                    $document['object']['amount']['currency'] = 'rub';
                    break;
                case 'currency-four-letters':
                    $document['object']['amount']['currency'] = 'RUBL';
                    break;
                case 'missing-object':
                    $document['object'] = null;
                    break;
                case 'missing-id':
                    unset($document['id']);
                    break;
                default:
                    throw new \LogicException('Unknown invalid document case '.$case.'.');
            }
        };

        return $this->notificationBody('payment.succeeded', $closure);
    }

    /** @return array<string, mixed> */
    private function paymentObject(string $event): array
    {
        $document = [
            'id' => $this->gatewayPaymentId,
            'status' => 'payment.canceled' === $event ? 'canceled' : 'succeeded',
            'paid' => 'payment.canceled' !== $event,
            'amount' => ['value' => '198.00', 'currency' => 'RUB'],
            'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $this->groupId,
                'payment_attempt_id' => $this->paymentId,
                'payment_version' => '1',
            ],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$this->gatewayPaymentId],
            'created_at' => '2026-11-30T09:00:00.123Z',
            'expires_at' => '2026-11-30T10:00:00.123Z',
            'test' => true,
        ];
        if ('payment.canceled' === $event) {
            $document['cancellation_details'] = ['party' => 'payer', 'reason' => 'canceled_by_payer'];
        } else {
            $document['captured_at'] = '2026-11-30T09:05:00.123456Z';
        }

        return $document;
    }

    /** @return array<string, mixed> */
    private function refundObject(): array
    {
        return [
            'id' => 'rf-'.$this->eventId.'-default',
            'payment_id' => $this->gatewayPaymentId,
            'status' => 'succeeded',
            'amount' => ['value' => '50.00', 'currency' => 'RUB'],
            'description' => 'Отмена записи',
            'created_at' => '2026-11-30T09:20:00.000Z',
        ];
    }

    private function notificationId(): string
    {
        // The prefix ties every notification of a scenario to its own event, so
        // a failed run leaves no row that a later run would accept as a repeat.
        return 'wh-'.$this->eventId.'-'.bin2hex(random_bytes(4));
    }

    private function notificationIdOf(string $body): string
    {
        $document = $this->decode($body);
        self::assertIsString($document['id'] ?? null);

        return (string) $document['id'];
    }

    private function objectIdOf(string $body): string
    {
        $document = $this->decode($body);
        $object = $document['object'] ?? null;
        self::assertIsArray($object);
        self::assertIsString($object['id'] ?? null);

        return (string) $object['id'];
    }

    /** @return array<string, mixed> */
    private function decode(string $body): array
    {
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    /** @return array<string, null|string> */
    private function invalidSignatureHeaders(string $case, string $body): array
    {
        $signature = $this->sign($body);

        return match ($case) {
            'missing' => ['HTTP_X_GATEWAY_SIGNATURE' => null],
            'empty' => ['HTTP_X_GATEWAY_SIGNATURE' => ''],
            'no-prefix' => ['HTTP_X_GATEWAY_SIGNATURE' => substr($signature, strlen('sha256='))],
            'uppercase' => ['HTTP_X_GATEWAY_SIGNATURE' => strtoupper($signature)],
            'other-body' => ['HTTP_X_GATEWAY_SIGNATURE' => $this->sign($body.' ')],
            'other-secret' => ['HTTP_X_GATEWAY_SIGNATURE' => $this->sign($body, 'another-secret')],
            'truncated' => ['HTTP_X_GATEWAY_SIGNATURE' => substr($signature, 0, -1)],
            'unsigned-invalid-document' => ['HTTP_X_GATEWAY_SIGNATURE' => null],
            default => throw new \LogicException('Unknown signature case '.$case.'.'),
        };
    }

    private function sign(string $body, ?string $secret = null): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret ?? $this->gatewaySecret());
    }

    /** The secret the application verifies with, without duplicating its default. */
    private function gatewaySecret(): string
    {
        $secret = $_ENV['PAYMENT_GATEWAY_SECRET'] ?? $_SERVER['PAYMENT_GATEWAY_SECRET'] ?? getenv('PAYMENT_GATEWAY_SECRET');

        return is_string($secret) && '' !== $secret ? $secret : self::DEFAULT_GATEWAY_SECRET;
    }

    /**
     * Posts one delivery the way the gateway double does.
     *
     * A `null` override removes a header, which is how an unsigned or a
     * header-less delivery is reproduced.
     *
     * @param array<string, null|string> $overrides
     */
    private function deliver(string $body, array $overrides = []): void
    {
        $document = json_decode($body, true);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => is_array($document) && is_string($document['id'] ?? null) ? $document['id'] : '',
            'HTTP_X_GATEWAY_SIGNATURE' => $this->sign($body),
        ];
        foreach ($overrides as $name => $value) {
            if (null === $value) {
                unset($headers[$name]);
            } else {
                $headers[$name] = $value;
            }
        }

        $this->client->request('POST', self::CALLBACK, [], [], $headers, $body);
    }

    private function assertAccepted(string $notificationId, bool $duplicate): void
    {
        $response = $this->client->getResponse();
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/json', strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0])));
        self::assertSame([
            'status' => 'accepted',
            'eventId' => $notificationId,
            'duplicate' => $duplicate,
        ], $this->json());
    }

    private function assertRejected(int $status, string $code): void
    {
        $response = $this->client->getResponse();
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/json', strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0])));
        self::assertSame($code, $this->json()['error']['code'] ?? null);
        self::assertIsString($this->json()['error']['message'] ?? null);
        self::assertIsString($this->json()['error']['requestId'] ?? null);
    }

    /** @return array<string, mixed> */
    private function errorDetails(): array
    {
        $details = $this->json()['error']['details'] ?? null;
        self::assertIsArray($details);

        return $details;
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $document = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    private function inboxCount(): int
    {
        return (int) $this->db->fetchOne(
            'SELECT count(*) FROM payment_webhook WHERE gateway_event_id LIKE ?',
            ['wh-'.$this->eventId.'-%'],
        );
    }

    /** @return array<string, mixed> */
    private function acceptedRow(string $notificationId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT id::text AS id, event_type, gateway_payment_id, gateway_refund_id, payment_id::text AS payment_id,
                    processing_status, result, last_error, processed_at::text AS processed_at, payload_hash,
                    encode(raw_body, 'hex') AS raw_body_hex, received_at::text AS received_at
             FROM payment_webhook WHERE gateway_event_id = ?",
            [$notificationId],
        );
        self::assertIsArray($row, 'Уведомление '.$notificationId.' не сохранено');

        return $row;
    }

    /** @return array<string, mixed> */
    private function paymentSnapshot(): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT status, offered, gateway_payment_id, captured_at::text AS captured_at,
                    webhook_received_at::text AS webhook_received_at, succeeded_at::text AS succeeded_at,
                    failed_at::text AS failed_at, accounted_at::text AS accounted_at, review_status
             FROM payment WHERE id = ?",
            [$this->paymentId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function seatSnapshot(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status, price_amount_minor::text AS price_amount_minor
             FROM registration WHERE group_id = ? ORDER BY id',
            [$this->groupId],
        );
    }

    /**
     * @param array<string, mixed>       $payment
     * @param list<array<string, mixed>> $seats
     */
    private function assertRecordsUnchanged(array $payment, array $seats): void
    {
        self::assertSame($payment, $this->paymentSnapshot(), 'Попытка не изменилась');
        self::assertSame($seats, $this->seatSnapshot(), 'Места не изменились');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]), 'Новая попытка не создана');
    }

    private function seedAttempt(string $seatCreatedAt): string
    {
        $seatIds = [];
        for ($index = 0; $index < 2; ++$index) {
            $seatId = $this->seedSeat($this->eventId, 'pay-webhook-seat-'.$index.'-'.$this->eventId.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdCreatedAt' => $seatCreatedAt,
                'holdExpiresAt' => $this->holdExpiresAt,
                'groupId' => $this->groupId,
            ]);
            $this->db->executeStatement("UPDATE registration SET price_amount_minor = 9900, price_currency = 'RUB' WHERE id = ?", [$seatId]);
            $seatIds[] = $seatId;
        }

        $paymentId = $this->uuid();
        $requestBody = json_encode([
            'amount' => ['value' => '198.00', 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $this->groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => '1',
            ],
            'notification_url' => 'http://api:8000/_internal/payment/notifications',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->executeStatement(
            "INSERT INTO payment (id, group_id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                                  idempotency_key, request_body, created_at, updated_at, status, offered, review_status,
                                  gateway_payment_id, redirect_url)
             VALUES (?, ?, 1, 1, ?, 19800, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), 'pending', true,
                     'not_required', ?, ?)",
            [$paymentId, $this->groupId, $this->holdExpiresAt, 'eh-'.bin2hex(random_bytes(8)), $requestBody, $this->gatewayPaymentId, 'http://gateway.test/pay/'.$this->gatewayPaymentId],
        );
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement(
                'INSERT INTO payment_breakdown (id, price_amount_minor, payment_id, registration_id) VALUES (gen_random_uuid(), 9900, ?, ?)',
                [$paymentId, $seatId],
            );
        }

        return $paymentId;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
