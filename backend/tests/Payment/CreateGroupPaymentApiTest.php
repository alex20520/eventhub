<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Registration\CreateRegistration;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Task 1.2 only: storing one payment attempt for the current group composition
 * and creating the gateway payment. Notifications, status reads, seat
 * confirmation and background recovery belong to later tasks.
 *
 * These scenarios deliberately do not wrap the test in a database transaction:
 * the gateway mock runs after the attempt commit and asserts that no service
 * transaction and no shared event row lock are held during the external call.
 */
#[TestDox('Создание общей оплаты заявки через реальный Symfony HTTP kernel')]
final class CreateGroupPaymentApiTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $token;
    /** @var list<string> */
    private array $userIds = [];
    /** @var list<array{method: string, url: string, options: array<string, mixed>, body: string, key: ?string}> */
    private array $gatewayRequests = [];
    private \Closure $gatewayResponder;
    private MockHttpClient $gateway;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->eventId = 'pay-api-'.bin2hex(random_bytes(5));
        [$this->authorId, $this->token] = $this->session('pay-author');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);

        $this->gatewayRequests = [];
        $this->gatewayResponder = $this->successfulGateway();
        $this->gateway = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
            self::assertSame(0, (int) $this->db->fetchOne(
                "SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation
                 WHERE c.relname = 'event_content' AND l.pid = pg_backend_pid() AND l.mode = 'RowShareLock'",
            ), 'Шлюз нельзя вызывать под блокировкой мероприятия');
            $this->gatewayRequests[] = [
                'method' => $method,
                'url' => $url,
                'options' => $options,
                'body' => (string) ($options['body'] ?? ''),
                'key' => $this->idempotencyKey($options),
            ];

            return ($this->gatewayResponder)($method, $url, $options);
        });
        self::getContainer()->set('http_client', $this->gateway);
    }

    protected function tearDown(): void
    {
        $groups = 'SELECT id FROM registration_group WHERE event_id = ?';
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$userId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Автор получает точную сумму снимка, исходный срок и неизменяемое тело POST без транзакции и блокировки')]
    public function testAuthorCreatesOneAttemptWithExactSnapshotBodyAndOriginalDeadline(): void
    {
        [$groupId, $deadline, $seatIds] = $this->seedPaidGroup(2);
        $this->db->executeStatement('UPDATE event_content SET title = ? WHERE source_id = ?', [str_repeat('🎟', 100), $this->eventId]);

        $this->post($groupId, ['paymentVersion' => 1], 'client-create');

        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $payment = $this->data();
        self::assertSame($groupId, $payment['groupId']);
        self::assertSame(1, $payment['paymentVersion']);
        self::assertSame(1, $payment['currentPaymentVersion']);
        self::assertSame(1, $payment['attemptNumber']);
        self::assertSame('pending', $payment['status']);
        self::assertSame(19800, $payment['amountMinor']);
        self::assertSame('RUB', $payment['currency']);
        self::assertSame((new \DateTimeImmutable($deadline))->getTimestamp(), (new \DateTimeImmutable($payment['holdExpiresAt']))->getTimestamp());
        self::assertStringContainsString('/pay/', (string) $payment['redirectUrl']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        self::assertCount(1, $this->gatewayRequests);
        $request = $this->gatewayRequests[0];
        self::assertSame('POST', $request['method']);
        self::assertStringEndsWith('/v1/payments', $request['url']);
        self::assertStringStartsWith('Basic ', (string) $this->header($request, 'Authorization'));
        self::assertSame('application/json', $this->header($request, 'Content-Type'));

        $body = json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('198.00', $body['amount']['value']);
        self::assertSame('RUB', $body['amount']['currency']);
        self::assertSame($groupId, $body['metadata']['order_id']);
        self::assertSame($payment['paymentId'], $body['metadata']['payment_attempt_id']);
        self::assertSame('1', $body['metadata']['payment_version']);
        self::assertArrayNotHasKey('paymentVersion', $body);
        self::assertArrayNotHasKey('author', $body);
        // The gateway limits description by JavaScript (UTF-16 code unit) length.
        self::assertLessThanOrEqual(128, intdiv(strlen(mb_convert_encoding($body['description'], 'UTF-16LE', 'UTF-8')), 2));

        self::assertSame($request['body'], $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE id = ?", [$payment['paymentId']]));
        self::assertSame($request['key'], $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE id = ?', [$payment['paymentId']]));
        self::assertSame(19800, (int) $this->db->fetchOne('SELECT amount_minor FROM payment WHERE id = ?', [$payment['paymentId']]));
        self::assertSame((new \DateTimeImmutable($deadline))->getTimestamp(), (new \DateTimeImmutable((string) $this->db->fetchOne('SELECT hold_expires_at FROM payment WHERE id = ?', [$payment['paymentId']])))->getTimestamp());
        self::assertSame(['9900', '9900'], $this->db->fetchFirstColumn('SELECT price_amount_minor::text FROM payment_breakdown WHERE payment_id = ? ORDER BY id', [$payment['paymentId']]));
        self::assertCount(2, $seatIds);
        // Current Bitrix price does not participate: the stored seat price wins.
        self::assertSame(250000, (int) $this->db->fetchOne('SELECT price_amount_minor FROM event_content WHERE source_id = ?', [$this->eventId]));
    }

    #[TestDox('Платить может только автор: чужой, администратор, неизвестная и неверная группа дают одинаковый 404')]
    public function testOnlyTheAuthorCanCreateThePayment(): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        [, $foreignToken] = $this->session('pay-foreign');
        [$adminId, $adminToken] = $this->session('pay-admin');
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [json_encode(['ROLE_PARTICIPANT', 'ROLE_ADMIN'], JSON_THROW_ON_ERROR), $adminId]);

        $this->authAs($foreignToken);
        $this->post($groupId, ['paymentVersion' => 1], 'foreign');
        $this->assertError(404, 'registration_group_not_found');

        $this->authAs($adminToken);
        $this->post($groupId, ['paymentVersion' => 1], 'admin');
        $this->assertError(404, 'registration_group_not_found');

        $this->authAs($this->token);
        $this->post('00000000-0000-4000-8000-'.bin2hex(random_bytes(6)), ['paymentVersion' => 1], 'unknown');
        $this->assertError(404, 'registration_group_not_found');

        $this->post('not-a-uuid', ['paymentVersion' => 1], 'invalid');
        $this->assertError(404, 'registration_group_not_found');

        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->post($groupId, ['paymentVersion' => 1], 'guest');
        $this->assertError(401, 'unauthorized');
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertCount(0, $this->gatewayRequests);
    }

    #[TestDox('Строгое тело: лишние поля, отсутствующая и неположительная версия и длинный ключ дают 422')]
    public function testStrictRequestBodyIsRejectedWithoutAttempt(): void
    {
        [$groupId] = $this->seedPaidGroup(1);

        $this->post($groupId, ['paymentVersion' => 1, 'amount' => 9900], 'extra');
        $this->assertError(422, 'invalid_payment_request');

        $this->post($groupId, [], 'missing');
        $this->assertError(422, 'invalid_payment_request');

        $this->post($groupId, ['paymentVersion' => 0], 'zero');
        $this->assertError(422, 'invalid_payment_request');

        $this->post($groupId, ['paymentVersion' => 1.5], 'fractional');
        $this->assertError(422, 'invalid_payment_request');

        $this->post($groupId, ['paymentVersion' => '1'], 'string');
        $this->assertError(422, 'invalid_payment_request');

        $this->post($groupId, ['paymentVersion' => true], 'boolean');
        $this->assertError(422, 'invalid_payment_request');

        $this->post($groupId, ['paymentVersion' => 1], str_repeat('k', 201));
        $this->assertError(422, 'invalid_payment_request');

        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertCount(0, $this->gatewayRequests);
    }

    #[TestDox('Разные клиентские ключи для одной версии возвращают одну попытку и один внешний платёж')]
    public function testDifferentClientKeysForOneVersionReturnOneAttempt(): void
    {
        [$groupId] = $this->seedPaidGroup(1);

        $this->post($groupId, ['paymentVersion' => 1], 'first-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $first = $this->data();

        $this->post($groupId, ['paymentVersion' => 1], 'second-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        $second = $this->data();

        self::assertSame($first['paymentId'], $second['paymentId']);
        self::assertSame($first['redirectUrl'], $second['redirectUrl']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertCount(1, $this->gatewayRequests);

        // The second key is durably linked to the same attempt. After a
        // composition change it still returns that attempt, not a new payment.
        $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);
        $this->post($groupId, ['paymentVersion' => 1], 'second-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        self::assertSame($first['paymentId'], $this->data()['paymentId']);
        self::assertNull($this->data()['redirectUrl']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertCount(1, $this->gatewayRequests);
    }

    #[TestDox('Устаревшая paymentVersion не создаёт попытку для новой версии состава')]
    public function testStaleVersionDoesNotCreateAnAttempt(): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);

        $this->post($groupId, ['paymentVersion' => 1], 'stale');

        $this->assertError(409, 'payment_version_conflict');
        self::assertSame(['requestedVersion' => 1, 'currentVersion' => 2], $this->data()['error']['details']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertCount(0, $this->gatewayRequests);
    }

    #[TestDox('Повтор исходного ключа после смены состава возвращает прежнюю попытку без новой ссылки, другое тело конфликтует')]
    public function testClientReplayStaysLinkedToTheOriginalAttempt(): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        $this->post($groupId, ['paymentVersion' => 1], 'stable-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();

        $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$groupId]);

        $this->post($groupId, ['paymentVersion' => 1], 'stable-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        $replay = $this->data();
        self::assertSame($original['paymentId'], $replay['paymentId']);
        self::assertSame(1, $replay['paymentVersion']);
        self::assertSame(2, $replay['currentPaymentVersion']);
        self::assertNull($replay['redirectUrl'], 'Ссылка старой версии не предлагается');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));

        $this->post($groupId, ['paymentVersion' => 2], 'stable-key');
        $this->assertError(409, 'idempotency_key_conflict');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertCount(1, $this->gatewayRequests);
    }

    #[TestDox('Таймаут оставляет unknown-попытку, а повтор восстанавливает тот же внешний ID исходными ключом и телом')]
    public function testTimeoutIsRetriedWithTheStoredKeyAndBody(): void
    {
        [$groupId] = $this->seedPaidGroup(2);
        $this->gatewayResponder = static function (): never {
            throw new TransportException('timeout_commit');
        };

        $this->post($groupId, ['paymentVersion' => 1], 'timeout-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        $uncertain = $this->data();
        self::assertSame('uncertain', $uncertain['status']);
        self::assertNull($uncertain['redirectUrl']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->gatewayResponder = $this->successfulGateway('gw-timeout-'.$this->eventId);

        $this->post($groupId, ['paymentVersion' => 1], 'timeout-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        $recovered = $this->data();
        self::assertSame('pending', $recovered['status']);
        self::assertStringContainsString('gw-timeout-'.$this->eventId, (string) $recovered['redirectUrl']);

        self::assertCount(2, $this->gatewayRequests);
        self::assertSame($this->gatewayRequests[0]['key'], $this->gatewayRequests[1]['key']);
        self::assertSame($this->gatewayRequests[0]['body'], $this->gatewayRequests[1]['body']);
        self::assertSame($uncertain['paymentId'], $recovered['paymentId']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame('gw-timeout-'.$this->eventId, $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE group_id = ?', [$groupId]));
    }

    #[TestDox('Неоплачиваемая заявка и учтённая оплата не создают новую попытку')]
    #[DataProvider('nonPayableCases')]
    public function testNonPayableGroupDoesNotCreateAnAttempt(string $case, string $expectedCode, ?string $expectedReason): void
    {
        [$groupId] = $this->seedNonPayableGroup($case);

        $this->post($groupId, ['paymentVersion' => 1], 'nonpayable-'.$case);

        $this->assertError(409, $expectedCode);
        self::assertSame($expectedReason, $this->data()['error']['details']['reason'] ?? null);
        self::assertCount(0, $this->gatewayRequests);
    }

    /** @return iterable<string, array{string, string, null|string}> */
    public static function nonPayableCases(): iterable
    {
        yield 'бесплатная заявка' => ['free', 'payment_not_available', 'free'];
        yield 'истёкший срок брони' => ['expired', 'payment_not_available', 'hold_expired'];
        yield 'все места отменены' => ['cancelled', 'payment_not_available', 'no_pending_seats'];
        yield 'в заявке нет мест' => ['empty', 'payment_not_available', 'no_pending_seats'];
        yield 'оплата уже учтена' => ['accounted', 'payment_already_accounted', null];
    }

    #[TestDox('Действующий резерв снятого с публикации мероприятия можно оплатить')]
    public function testActiveHoldOnUnpublishedEventIsPayable(): void
    {
        [$groupId] = $this->seedPaidGroup(1, ['published' => false]);

        $this->post($groupId, ['paymentVersion' => 1], 'unpublished');

        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        self::assertNotNull($this->data()['redirectUrl']);
    }

    #[TestDox('Факт отмены известного платежа снимает попытку и позволяет новую на той же брони без коллизии разбивки')]
    public function testGatewayCancellationReleasesTheAttemptForANewOne(): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        $this->gatewayResponder = function (string $method, string $url, array $options) use ($groupId): MockResponse {
            // Simulate a concurrent create/replay that stores the known pending
            // fact for this external payment before delivering the final
            // cancellation. The later store must accept the cancellation for
            // the same id instead of throwing on a Pending attempt.
            $this->db->executeStatement(
                "UPDATE payment SET status = 'pending', gateway_payment_id = 'gw-same', redirect_url = 'http://gateway.test/pay/gw-same', updated_at = now() WHERE group_id = ?",
                [$groupId],
            );

            return $this->gatewayView($options, 'gw-same', 'canceled', [
                'cancellation_details' => ['party' => 'payer', 'reason' => 'canceled_by_payer'],
            ]);
        };

        $this->post($groupId, ['paymentVersion' => 1], 'canceled');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        self::assertSame('failed', $this->data()['status']);
        self::assertNull($this->data()['redirectUrl']);
        self::assertSame('failed', $this->db->fetchOne('SELECT status FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame('gw-same', $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));
        $firstRequest = $this->gatewayRequests[0];
        self::assertSame($firstRequest['key'], $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame($firstRequest['body'], $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE group_id = ?", [$groupId]));

        $this->gatewayResponder = $this->successfulGateway('gw-retry-'.$this->eventId);

        $this->post($groupId, ['paymentVersion' => 1], 'canceled-retry');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        self::assertSame(2, $this->data()['attemptNumber']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        // The second attempt must not reuse the first attempt's breakdown PK.
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$groupId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(DISTINCT id) FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(DISTINCT registration_id) FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$groupId]));
    }

    #[TestDox('Таймаут и HTTP-отказ повтора не доказывают отсутствие платежа: попытка, ключ и тело восстанавливаются без второго списания')]
    public function testTimeoutThenHttpRejectionKeepsTheOriginalAttemptForRecovery(): void
    {
        [$groupId] = $this->seedPaidGroup(2);
        $this->gatewayResponder = static function (): never {
            throw new TransportException('timeout_commit');
        };

        $this->post($groupId, ['paymentVersion' => 1], 'recovery-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        $first = $this->data();
        self::assertSame('uncertain', $first['status']);
        self::assertNull($first['redirectUrl']);
        $storedKey = (string) $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE group_id = ?', [$groupId]);
        $storedBody = (string) $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE group_id = ?", [$groupId]);

        $this->gatewayResponder = static fn (): MockResponse => new MockResponse('{"error":"unauthorized"}', [
            'http_code' => 401,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
        $this->post($groupId, ['paymentVersion' => 1], 'recovery-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        self::assertSame('uncertain', $this->data()['status']);
        self::assertNull($this->data()['redirectUrl']);
        self::assertSame('uncertain', $this->db->fetchOne('SELECT status FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));
        self::assertSame('open', $this->db->fetchOne('SELECT review_status FROM payment WHERE group_id = ?', [$groupId]));

        // A different client key while the outcome is unknown must replay the
        // same attempt, not create a replacement charge.
        $this->post($groupId, ['paymentVersion' => 1], 'another-client-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM registration_request_key WHERE group_id = ?', [$groupId]));

        $this->gatewayResponder = $this->successfulGateway('gw-recovered');
        $this->post($groupId, ['paymentVersion' => 1], 'recovery-key');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentResponse');
        self::assertSame('pending', $this->data()['status']);
        self::assertStringContainsString('gw-recovered', (string) $this->data()['redirectUrl']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame($storedKey, $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame($storedBody, $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE group_id = ?", [$groupId]));
        self::assertCount(4, $this->gatewayRequests);
        foreach ($this->gatewayRequests as $request) {
            self::assertSame($storedKey, $request['key']);
            self::assertSame($storedBody, $request['body']);
        }
    }

    #[TestDox('Противоречивый известный внешний ID сохраняется с диагностикой, а не превращается в 500')]
    public function testConflictingKnownGatewayIdIsKeptForReview(): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        $this->gatewayResponder = static function (): never {
            throw new TransportException('timeout_commit');
        };
        $this->post($groupId, ['paymentVersion' => 1], 'conflict-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');

        $this->db->executeStatement("UPDATE payment SET gateway_payment_id = 'gw-known' WHERE group_id = ?", [$groupId]);
        $this->gatewayResponder = fn (string $method, string $url, array $options): MockResponse => $this->gatewayView($options, 'gw-other', 'pending');
        $this->post($groupId, ['paymentVersion' => 1], 'conflict-key');
        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        self::assertSame('uncertain', $this->data()['status']);
        self::assertNull($this->data()['redirectUrl']);
        self::assertSame('gw-known', $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame('open', $this->db->fetchOne('SELECT review_status FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
    }

    #[TestDox('Успешный ответ шлюза сохраняет точное время списания с микросекундами и не подтверждает места')]
    public function testSucceededGatewayAnswerStoresExactCaptureTime(): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        $this->gatewayResponder = fn (string $method, string $url, array $options): MockResponse => $this->gatewayView($options, 'gw-success', 'succeeded');

        $this->post($groupId, ['paymentVersion' => 1], 'succeeded');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        self::assertSame('succeeded', $this->data()['status']);
        self::assertNull($this->data()['redirectUrl']);
        self::assertSame('2026-11-30 09:05:00.123456', $this->db->fetchOne(
            "SELECT to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM payment WHERE group_id = ?",
            [$groupId],
        ));
        self::assertNull($this->db->fetchOne('SELECT accounted_at FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame('succeeded', $this->db->fetchOne('SELECT status FROM payment WHERE group_id = ?', [$groupId]));
    }

    #[TestDox('Небезопасный или противоречивый ответ шлюза остаётся unknown/review без ссылки и без 500')]
    #[DataProvider('invalidGatewayAnswers')]
    public function testInvalidGatewayAnswerIsKeptForReview(string $case): void
    {
        [$groupId] = $this->seedPaidGroup(1);
        $this->gatewayResponder = $this->invalidGatewayAnswer($case);

        $this->post($groupId, ['paymentVersion' => 1], 'invalid-'.$case);

        $this->assertJsonResponse($this->client->getResponse(), 202, 'GroupPaymentResponse');
        self::assertSame('uncertain', $this->data()['status']);
        self::assertNull($this->data()['redirectUrl']);
        self::assertSame('uncertain', $this->db->fetchOne('SELECT status FROM payment WHERE group_id = ?', [$groupId]));
        self::assertNull($this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame('open', $this->db->fetchOne('SELECT review_status FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidGatewayAnswers(): iterable
    {
        yield 'metadata не соответствует сохранённому attempt' => ['metadata-mismatch'];
        yield 'внешний ID содержит NUL' => ['gateway-id-nul'];
        yield 'ссылка длиннее 2048' => ['redirect-too-long'];
        yield 'ссылка не абсолютная' => ['redirect-malformed'];
        yield 'успех без captured_at' => ['capture-missing'];
        yield 'относительный captured_at' => ['capture-relative'];
        yield 'несуществующая календарная дата' => ['capture-invalid-date'];
        yield 'больше шести долей секунды' => ['capture-too-precise'];
        yield 'NUL в captured_at' => ['capture-nul'];
    }

    #[TestDox('Одновременные разные клиентские ключи создают одну попытку и один внешний платёж')]
    public function testConcurrentDifferentClientKeysCreateOneAttempt(): void
    {
        [$groupId] = $this->seedPaidGroup(2);
        $names = [];
        $inputs = [];
        $processes = [];
        $results = [];
        $waiting = 0;

        try {
            foreach (['race-key-a', 'race-key-b'] as $key) {
                $name = 'pay-race-'.bin2hex(random_bytes(4));
                $names[] = $name;
                $input = new InputStream();
                $inputs[] = $input;
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/registration-race.php', 'payment', $groupId, $key, $this->authorId],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'REGISTRATION_RACE_NAME' => $name],
                    $input,
                    30,
                );
                $processes[] = $process;
                $process->start();
            }
            foreach ($processes as $process) {
                self::assertTrue(
                    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')),
                    $process->getErrorOutput(),
                );
            }

            $this->db->beginTransaction();
            $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$this->eventId]);
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }
            $until = microtime(true) + 10;
            do {
                foreach ($processes as $process) {
                    $process->isRunning();
                }
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne(
                    "SELECT count(*) FROM pg_stat_activity WHERE application_name IN (?) AND wait_event_type = 'Lock'",
                    [$names],
                    [ArrayParameterType::STRING],
                );
                if (2 === $waiting) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $until);
            self::assertSame(2, $waiting, 'Оба запроса должны одновременно ждать блокировку мероприятия.');
            $this->db->commit();

            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $line = null;
                foreach (explode("\n", trim($process->getOutput())) as $candidate) {
                    if (str_starts_with($candidate, 'RESULT:')) {
                        $line = $candidate;
                    }
                }
                self::assertNotNull($line, $process->getOutput().' '.$process->getErrorOutput());
                $results[] = json_decode(substr((string) $line, 7), true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }

        self::assertCount(2, $results);
        self::assertSame($results[0]['paymentId'], $results[1]['paymentId']);
        self::assertSame($results[0]['gatewayPaymentId'], $results[1]['gatewayPaymentId']);
        self::assertNotNull($results[0]['gatewayPaymentId']);
        self::assertSame($results[0]['gatewayKey'], $results[1]['gatewayKey']);
        self::assertSame($results[0]['requestBody'], $results[1]['requestBody']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(DISTINCT gateway_payment_id) FROM payment WHERE group_id = ?', [$groupId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$groupId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(DISTINCT id) FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$groupId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM registration_request_key WHERE group_id = ?', [$groupId]));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(DISTINCT response_snapshot->>'paymentId') FROM registration_request_key WHERE group_id = ?", [$groupId]));
    }

    /** @return array{string, string, list<string>} */
    private function seedPaidGroup(int $seats = 1, array $eventOverrides = [], ?string $holdExpiresAt = null): array
    {
        $this->seedEvent($this->eventId, [
            'capacity' => 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            ...$eventOverrides,
        ]);
        $groupId = $this->seedGroup($this->eventId, $this->authorId);
        $deadline = $holdExpiresAt ?? (new \DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:sP');
        // Keep the historical reservation valid for active and already-expired
        // fixtures: the original hold lasted HOLD_MINUTES before this deadline.
        $holdCreatedAt = (new \DateTimeImmutable($deadline))
            ->sub(new \DateInterval('PT'.CreateRegistration::HOLD_MINUTES.'M'))
            ->format('Y-m-d H:i:sP');
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?', [$deadline, $groupId]);
        $seatIds = [];
        for ($index = 0; $index < $seats; ++$index) {
            $seatId = $this->seedSeat($this->eventId, 'pay-seat-'.$index.'-'.$this->eventId.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdCreatedAt' => $holdCreatedAt,
                'holdExpiresAt' => $deadline,
                'groupId' => $groupId,
            ]);
            $this->db->executeStatement("UPDATE registration SET price_amount_minor = 9900, price_currency = 'RUB' WHERE id = ?", [$seatId]);
            $seatIds[] = $seatId;
        }

        return [$groupId, $deadline, $seatIds];
    }

    /** @return array{string} */
    private function seedNonPayableGroup(string $case): array
    {
        if ('free' === $case) {
            $this->seedEvent($this->eventId, ['capacity' => 10]);
            $groupId = $this->seedGroup($this->eventId, $this->authorId);
            $this->seedSeat($this->eventId, 'free-'.$this->eventId.'@example.org', $this->authorId, ['status' => 'confirmed', 'groupId' => $groupId]);

            return [$groupId];
        }
        if ('accounted' === $case) {
            [$groupId] = $this->seedPaidGroup(1);
            $this->db->executeStatement(
                "INSERT INTO payment (status, offered, review_status, updated_at, id, payment_version, attempt_number, hold_expires_at, amount_minor, currency, idempotency_key, request_body, created_at, group_id, gateway_payment_id, captured_at, succeeded_at, accounted_at)
                 VALUES ('succeeded', false, 'not_required', now(), gen_random_uuid(), 1, 1, now() + interval '10 minutes', 9900, 'RUB', ?, convert_to('{}', 'UTF8'), now(), ?, ?, now(), now(), now())",
                ['seed-'.bin2hex(random_bytes(8)), $groupId, 'gw-seed-'.bin2hex(random_bytes(8))],
            );

            return [$groupId];
        }

        $past = (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:sP');
        $future = (new \DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:sP');
        if ('expired' === $case) {
            return [$this->seedPaidGroup(1, [], $past)[0]];
        }

        [$groupId] = $this->seedPaidGroup(1, [], $future);
        if ('cancelled' === $case) {
            $this->db->executeStatement("UPDATE registration SET status = 'cancelled', cancelled_at = now() WHERE group_id = ?", [$groupId]);
        } else {
            $this->db->executeStatement('DELETE FROM registration WHERE group_id = ?', [$groupId]);
        }

        return [$groupId];
    }

    private function post(string $groupId, array $body, ?string $key): void
    {
        $server = null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key];
        $this->client->jsonRequest('POST', '/api/v1/registration-groups/'.$groupId.'/payments', $body, $server);
    }

    private function authAs(string $token): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    /** @return array{string, string} */
    private function session(string $prefix): array
    {
        $user = $this->seedUser($prefix.'-'.bin2hex(random_bytes(5)).'@example.org');
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $token)],
        );
        $this->userIds[] = $user;

        return [$user, $token];
    }

    /**
     * A gateway answer whose amount and metadata match the attempt snapshot, as
     * the real idempotent gateway does for the stored key and body.
     */
    private function successfulGateway(?string $fixedId = null): \Closure
    {
        return fn (string $method, string $url, array $options): MockResponse => $this->gatewayView(
            $options,
            $fixedId ?? 'gw-'.bin2hex(random_bytes(5)),
        );
    }

    /** @param array<string, mixed> $overrides null removes a document key */
    private function gatewayView(array $options, string $id, string $status = 'pending', array $overrides = []): MockResponse
    {
        $body = json_decode((string) ($options['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $document = [
            'id' => $id,
            'status' => $status,
            'paid' => 'succeeded' === $status,
            'amount' => $body['amount'] ?? ['value' => '99.00', 'currency' => 'RUB'],
            'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
            'description' => $body['description'] ?? 'test',
            'metadata' => $body['metadata'] ?? [],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$id],
            'created_at' => '2026-11-30T09:00:00Z',
            'expires_at' => '2026-11-30T10:00:00Z',
            'test' => true,
        ];
        if ('succeeded' === $status) {
            $document['captured_at'] = '2026-11-30T09:05:00.123456Z';
        }
        foreach ($overrides as $key => $value) {
            if (null === $value) {
                unset($document[$key]);
            } else {
                $document[$key] = $value;
            }
        }

        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    private function invalidGatewayAnswer(string $case): \Closure
    {
        return function (string $method, string $url, array $options) use ($case): MockResponse {
            return match ($case) {
                'metadata-mismatch' => $this->gatewayView($options, 'gw-meta', 'pending', [
                    'metadata' => ['order_id' => 'foreign', 'payment_attempt_id' => 'foreign', 'payment_version' => '1'],
                ]),
                'gateway-id-nul' => $this->gatewayView($options, "gw\0bad"),
                'redirect-too-long' => $this->gatewayView($options, 'gw-long', 'pending', [
                    'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/'.str_repeat('a', 2049)],
                ]),
                'redirect-malformed' => $this->gatewayView($options, 'gw-malformed', 'pending', [
                    'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'not-an-absolute-url'],
                ]),
                'capture-missing' => $this->gatewayView($options, 'gw-missing-capture', 'succeeded', ['captured_at' => null]),
                'capture-relative' => $this->gatewayView($options, 'gw-relative-capture', 'succeeded', ['captured_at' => 'tomorrow']),
                'capture-invalid-date' => $this->gatewayView($options, 'gw-invalid-date', 'succeeded', ['captured_at' => '2026-02-30T12:00:00Z']),
                'capture-too-precise' => $this->gatewayView($options, 'gw-too-precise', 'succeeded', ['captured_at' => '2026-11-30T12:00:00.1234567Z']),
                'capture-nul' => $this->gatewayView($options, 'gw-nul-capture', 'succeeded', ['captured_at' => "2026-11-30T12:00:00\0Z"]),
                default => throw new \LogicException('Unknown invalid gateway answer case.'),
            };
        };
    }

    /** @param array<string, mixed> $request */
    private function header(array $request, string $name): ?string
    {
        foreach ($request['options']['headers'] as $header) {
            if (0 === strncasecmp($header, $name.':', strlen($name) + 1)) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    /** @param array<string, mixed> $options */
    private function idempotencyKey(array $options): ?string
    {
        return $this->header(['options' => $options], 'Idempotency-Key');
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertError(int $status, string $code): void
    {
        self::assertSame($status, $this->client->getResponse()->getStatusCode());
        self::assertSame('application/json', strtolower(trim(explode(';', (string) $this->client->getResponse()->headers->get('Content-Type'))[0])));
        self::assertSame($code, $this->data()['error']['code'] ?? null);
    }
}
