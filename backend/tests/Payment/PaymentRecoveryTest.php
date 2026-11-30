<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Задача 1.6: фоновая сверка незавершённых попыток оплаты.
 *
 * Сценарии вызывают настоящую команду и используют сохранённый снимок попытки.
 * Подменён только шлюз: он фиксирует метод, URL, тело и ключ каждого запроса.
 * Как и выданный шлюз, на повтор POST возвращает исходный ответ создания,
 * а на GET текущее состояние. Проверяются сохранённые попытки, деньги,
 * сроки и места, а не только вызовы подменённого клиента.
 *
 * При неизвестном внешнем ID восстановление повторяет сохранённые байты POST
 * и ключ, затем читает платёж по ID. Второй платёж не создаётся, бронь
 * не продлевается, а сбой шлюза оставляет диагностируемое ожидание.
 */
#[TestDox('Фоновая сверка незавершённых попыток оплаты')]
final class PaymentRecoveryTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string COMMAND = 'app:payment:reconcile';
    private const string CALLBACK = '/_internal/payment/notifications';

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $groupId;
    private string $holdExpiresAt;
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];
    /** @var list<array{method: string, url: string, body: string, key: ?string}> */
    private array $gatewayRequests = [];
    /** @var array<string, array<string, mixed>> */
    private array $gatewayDocuments = [];
    private ?\Closure $postResponder = null;
    private ?\Closure $getResponder = null;
    private MockHttpClient $gateway;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);

        $this->eventId = 'pay-recovery-'.bin2hex(random_bytes(5));
        $this->eventIds = [$this->eventId];
        $this->seedEvent($this->eventId, [
            'capacity' => 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            'startsAt' => (new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:sP'),
        ]);
        $this->authorId = $this->seedUser('pay-recovery-author-'.$this->eventId.'@example.org');
        $this->userIds = [$this->authorId];
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->holdExpiresAt = (new \DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:sP');
        $this->db->executeStatement(
            'UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?',
            [$this->holdExpiresAt, $this->groupId],
        );

        $this->gatewayRequests = [];
        $this->gatewayDocuments = [];
        $this->gateway = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
            $this->gatewayRequests[] = [
                'method' => $method,
                'url' => $url,
                'body' => (string) ($options['body'] ?? ''),
                'key' => $this->idempotencyKey($options),
            ];

            if ('POST' === $method) {
                return ($this->postResponder ?? throw new \LogicException('Unexpected gateway POST.'))($url, $options);
            }
            if ('GET' === $method && 1 === preg_match('#/v1/payments/([^/?]+)/?$#', $url, $matches)) {
                return ($this->getResponder ?? throw new \LogicException('Unexpected gateway GET.'))($matches[1], $options);
            }

            throw new \LogicException('Unexpected gateway call '.$method.' '.$url);
        });
        self::getContainer()->set('http_client', $this->gateway);
    }

    protected function tearDown(): void
    {
        foreach ($this->eventIds as $eventId) {
            $groups = 'SELECT id FROM registration_group WHERE event_id = ?';
            $this->db->executeStatement(
                "DELETE FROM email_delivery WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                    OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
                [$eventId, $eventId],
            );
            $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id LIKE ?', ['wh-'.$eventId.'-%']);
            $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
        }
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$userId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('timeout_commit: исходное тело и ключ повторяются, затем платёж читается по известному ID')]
    public function testTimeoutCommitReplaysTheExactStoredRequestAndThenReadsByKnownId(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        [$paymentId, $storedKey, $storedBody] = $this->seedAttempt($seatIds, 'uncertain', null);
        $holdBefore = $this->deadlineSnapshot($paymentId);
        $gatewayId = 'gw-recovery-'.$this->eventId;

        // Шлюз сохранил платёж, но ответ потерян. Повтор POST возвращает
        // исходный pending, а GET текущее состояние.
        $this->postResponder = function (string $url, array $options) use ($gatewayId): MockResponse {
            $document = $this->paymentView($this->requestBody($options), $gatewayId, 'pending');
            $this->gatewayDocuments[$gatewayId] = $document;

            return $this->response($document);
        };
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);

        [$exitCode, $output] = $this->runReconcile();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'));
        self::assertStringEndsWith('/v1/payments', $this->gatewayRequests[0]['url']);
        self::assertStringEndsWith('/v1/payments/'.$gatewayId, $this->gatewayRequests[1]['url']);
        self::assertSame($storedKey, $this->gatewayRequests[0]['key'], 'Повтор идёт с исходным ключом идемпотентности');
        self::assertSame($storedBody, $this->gatewayRequests[0]['body'], 'Повтор идёт точными сохранёнными байтами POST');

        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('pending', $payment['status']);
        self::assertSame($gatewayId, $payment['gateway_payment_id']);
        self::assertStringEndsWith('/pay/'.$gatewayId, (string) $payment['redirect_url']);
        self::assertTrue((bool) $payment['offered'], 'Действующий резерв продолжает предлагать оплату');
        self::assertSame($holdBefore, $this->deadlineSnapshot($paymentId), 'Сроки не изменены');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]), 'Второй платёж не создан');
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatSnapshot(), 'status'));
        self::assertSame(2, count($seatIds));
    }

    #[TestDox('Рестарт после потери ответа продолжает ту же попытку тем же ключом и телом')]
    public function testRestartAfterLostAnswerContinuesTheSameAttempt(): void
    {
        $seatIds = $this->seedReservation(['Вера']);
        [$paymentId, $storedKey, $storedBody] = $this->seedAttempt($seatIds, 'created', null);
        $gatewayId = 'gw-restart-'.$this->eventId;

        // Процесс завершился после сохранения попытки, но до записи ответа POST.
        // Первый цикл восстановления тоже теряет ответ.
        $this->postResponder = static function (): never {
            throw new TransportException('timeout_commit');
        };
        [$firstExit, $firstOutput] = $this->runReconcile();

        self::assertSame(0, $firstExit, $firstOutput);
        $waiting = $this->paymentSnapshot($paymentId);
        self::assertSame('uncertain', $waiting['status'], 'Неизвестный исход остаётся ожиданием');
        self::assertNull($waiting['gateway_payment_id']);
        self::assertSame('not_required', $waiting['review_status'], 'Временная недоступность не выдаётся за конфликт');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]));

        // После перезапуска шлюз отвечает на сохранённую операцию.
        $this->postResponder = function (string $url, array $options) use ($gatewayId): MockResponse {
            $document = $this->paymentView($this->requestBody($options), $gatewayId, 'pending');
            $this->gatewayDocuments[$gatewayId] = $document;

            return $this->response($document);
        };
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        [$secondExit, $secondOutput] = $this->runReconcile();

        self::assertSame(0, $secondExit, $secondOutput);
        self::assertSame(['POST', 'POST', 'GET'], array_column($this->gatewayRequests, 'method'));
        foreach ([0, 1] as $index) {
            self::assertSame($storedKey, $this->gatewayRequests[$index]['key']);
            self::assertSame($storedBody, $this->gatewayRequests[$index]['body']);
        }
        $recovered = $this->paymentSnapshot($paymentId);
        self::assertSame('pending', $recovered['status']);
        self::assertSame($gatewayId, $recovered['gateway_payment_id']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]), 'Один платёж, а не второй');
        self::assertSame($storedKey, (string) $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame($storedBody, $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE id = ?", [$paymentId]));
    }

    #[TestDox('Ранний webhook до сохранения ответа не создаёт второй платёж, и успех применяется один раз')]
    public function testEarlyWebhookDoesNotCreateAnotherPayment(): void
    {
        $seatIds = $this->seedReservation(['Галина', 'Дмитрий']);
        [$paymentId] = $this->seedAttempt($seatIds, 'uncertain', null);
        $gatewayId = 'gw-early-'.$this->eventId;
        $capturedAt = $this->gatewayInstant('-2 minutes', '654321');

        // Подписанный успех приходит до сохранения внешнего ID из ответа POST.
        // Inbox надёжно хранит уведомление об этом же платеже.
        $notificationId = $this->deliver($this->paymentNotification($paymentId, $gatewayId, $capturedAt));
        $this->db->executeStatement(
            "UPDATE payment_webhook SET processing_status = 'received' WHERE gateway_event_id = ?",
            [$notificationId],
        );

        $this->postResponder = function (string $url, array $options) use ($gatewayId): MockResponse {
            // Повтор POST возвращает исходный ответ создания...
            $document = $this->paymentView($this->requestBody($options), $gatewayId, 'pending');
            $this->gatewayDocuments[$gatewayId] = $document;

            return $this->response($document);
        };
        $this->getResponder = function (string $id) use ($gatewayId, $capturedAt): MockResponse {
            // ...а GET уже сообщает о состоявшейся оплате.
            $document = $this->gatewayDocuments[$id];
            $document['status'] = 'succeeded';
            $document['paid'] = true;
            $document['captured_at'] = $capturedAt;
            $this->gatewayDocuments[$gatewayId] = $document;

            return $this->response($document);
        };

        [$exitCode, $output] = $this->runReconcile();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'));
        $recovered = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $recovered['status'], 'GET подтвердил тот же внешний платёж');
        self::assertSame($gatewayId, $recovered['gateway_payment_id']);
        self::assertSame($this->expectedUtc($capturedAt), $recovered['captured_at']);
        self::assertNull($recovered['accounted_at'], 'Сверка не подменяет применение подписанного уведомления');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(DISTINCT gateway_payment_id) FROM payment WHERE group_id = ?', [$this->groupId]));

        [$applyExit, $applyOutput] = $this->runApply();
        self::assertSame(0, $applyExit, $applyOutput);
        $applied = $this->paymentSnapshot($paymentId);
        self::assertNotNull($applied['accounted_at']);
        self::assertSame($this->expectedUtc($capturedAt), $applied['captured_at']);
        self::assertSame(['confirmed', 'confirmed'], array_column($this->seatSnapshot(), 'status'));
        self::assertSame($gatewayId, (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM registration WHERE group_id = ?', [$this->groupId]));
    }

    #[TestDox('Недоступность шлюза оставляет ожидание, а противоречие известного ID — безопасный payment_review')]
    public function testGatewayUnavailabilityKeepsDiagnosableWaitingOrReview(): void
    {
        $seatIds = $this->seedReservation(['Елена']);
        [$waitingId, $storedKey, $storedBody] = $this->seedAttempt($seatIds, 'uncertain', null);
        $holdBefore = $this->deadlineSnapshot($waitingId);

        $missingSeatIds = $this->seedReservation(['Жанна']);
        [$reviewId, , $reviewBody] = $this->seedAttempt($missingSeatIds, 'pending', 'gw-missing-'.$this->eventId, offered: false);

        $this->postResponder = static function (): never {
            throw new TransportException('gateway_unavailable');
        };
        $this->getResponder = fn (string $id): MockResponse => $this->response(['error' => 'not_found'], 404);

        [$exitCode, $output] = $this->runReconcile();

        self::assertSame(0, $exitCode, $output);
        $waiting = $this->paymentSnapshot($waitingId);
        self::assertSame('uncertain', $waiting['status'], 'Неизвестный POST остаётся ожиданием');
        self::assertNull($waiting['gateway_payment_id']);
        self::assertSame('not_required', $waiting['review_status']);
        self::assertSame($holdBefore, $this->deadlineSnapshot($waitingId), 'Срок не продлён');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE id = ?', [$waitingId]));
        $post = array_values(array_filter($this->gatewayRequests, static fn (array $request): bool => 'POST' === $request['method']));
        self::assertCount(1, $post);
        self::assertSame($storedKey, $post[0]['key']);
        self::assertSame($storedBody, $post[0]['body']);

        $review = $this->paymentSnapshot($reviewId);
        self::assertSame('pending', $review['status'], 'Известный факт не понижен до отказа');
        self::assertSame('gw-missing-'.$this->eventId, $review['gateway_payment_id'], 'Внешний ID не перезаписан');
        self::assertSame('open', $review['review_status']);
        self::assertStringContainsString('gateway_http_rejection_404', (string) $review['review_reason']);
        self::assertStringNotContainsString('Жанна', (string) $review['review_reason'], 'Диагностика без персональных данных');
        self::assertStringNotContainsString($reviewBody, (string) $review['review_reason'], 'Диагностика без тела POST');
    }

    #[TestDox('TTL шлюза не продлевает бронь EventHub и не выдаёт истёкшую ссылку')]
    public function testGatewayTtlNeverExtendsTheEventHubHold(): void
    {
        $pastHold = (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:sP');
        $seatIds = $this->seedReservation(['Зоя'], $pastHold);
        [$paymentId, , $storedBody] = $this->seedAttempt($seatIds, 'pending', 'gw-ttl-'.$this->eventId, $pastHold);
        $deadlinesBefore = $this->deadlineSnapshot($paymentId);
        $this->gatewayDocuments['gw-ttl-'.$this->eventId] = [
            ...$this->paymentView(json_decode($storedBody, true, 512, JSON_THROW_ON_ERROR), 'gw-ttl-'.$this->eventId, 'pending'),
            // Длительный TTL шлюза не должен продлевать бронь EventHub.
            'expires_at' => (new \DateTimeImmutable('+2 hours'))->format('Y-m-d\TH:i:s.v\Z'),
        ];
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        $this->postResponder = static function (): never {
            throw new \LogicException('Known gateway id must be read, not created again.');
        };

        [$exitCode, $output] = $this->runReconcile();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['GET'], array_column($this->gatewayRequests, 'method'));
        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('pending', $payment['status']);
        self::assertFalse((bool) $payment['offered'], 'Истёкшее предложение снято');
        self::assertSame('gw-ttl-'.$this->eventId, $payment['gateway_payment_id']);
        self::assertSame($deadlinesBefore, $this->deadlineSnapshot($paymentId), 'Ни один срок не изменён');
        self::assertSame(['pending_payment'], array_column($this->seatSnapshot(), 'status'), 'Просроченные места не восстановлены');

        $token = $this->session();
        $this->client->request('GET', '/api/v1/registration-groups/'.rawurlencode($this->groupId).'/payment-status', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $status = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($status['offer'], 'Истёкшая ссылка не предлагается');
        self::assertSame('pending', $status['payment']['status']);
        self::assertSame((new \DateTimeImmutable($pastHold))->format(\DateTimeInterface::RFC3339), $status['holdExpiresAt']);
    }

    #[TestDox('Гонка с подписанным успехом не перезаписывает уже записанное время списания')]
    public function testConcurrentSignedSuccessIsNotOverwrittenByTheReadAnswer(): void
    {
        $seatIds = $this->seedReservation(['Ирина']);
        [$paymentId, , $storedBody] = $this->seedAttempt($seatIds, 'pending', 'gw-race-'.$this->eventId);
        $gatewayId = 'gw-race-'.$this->eventId;
        $signedCapturedAt = $this->gatewayInstant('-3 minutes', '123456');
        $answeredCapturedAt = $this->gatewayInstant('-3 minutes', '999999');

        $this->gatewayDocuments[$gatewayId] = [
            ...$this->paymentView(json_decode($storedBody, true, 512, JSON_THROW_ON_ERROR), $gatewayId, 'succeeded'),
            'captured_at' => $answeredCapturedAt,
        ];
        $this->getResponder = function (string $id) use ($paymentId, $signedCapturedAt): MockResponse {
            // Подписанный успех сохраняется во время чтения шлюза.
            // Ответ, подготовленный раньше, не должен заменять уже
            // зафиксированное время списания.
            $this->db->executeStatement(
                "UPDATE payment SET status = 'succeeded', captured_at = ?, succeeded_at = now() WHERE id = ?",
                [$signedCapturedAt, $paymentId],
            );

            return $this->response($this->gatewayDocuments[$id]);
        };
        $this->postResponder = static function (): never {
            throw new \LogicException('Known gateway id must be read, not created again.');
        };

        [$exitCode, $output] = $this->runReconcile();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['GET'], array_column($this->gatewayRequests, 'method'));
        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $payment['status'], 'Записанный успех не понижен');
        self::assertSame($this->expectedUtc($signedCapturedAt), $payment['captured_at'], 'Записанное время не перезаписано');
        self::assertSame('open', $payment['review_status']);
        self::assertSame('captured_at_conflict', $payment['review_reason']);
        self::assertNull($payment['accounted_at'], 'Сверка не подтверждает места');
        self::assertSame(['pending_payment'], array_column($this->seatSnapshot(), 'status'));
    }

    #[TestDox('Противоречивый внешний ID не заменяет сохранённый и оставляет безопасный review')]
    public function testContradictoryExternalIdIsNotStored(): void
    {
        $seatIds = $this->seedReservation(['Ксения']);
        [$paymentId, , $storedBody] = $this->seedAttempt($seatIds, 'pending', 'gw-known-'.$this->eventId);
        $answerId = 'gw-other-'.$this->eventId;
        $this->gatewayDocuments[$answerId] = $this->paymentView(
            json_decode($storedBody, true, 512, JSON_THROW_ON_ERROR),
            $answerId,
            'pending',
        );
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$answerId]);
        $this->postResponder = static function (): never {
            throw new \LogicException('Known gateway id must be read, not created again.');
        };

        [$exitCode, $output] = $this->runReconcile();

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['GET'], array_column($this->gatewayRequests, 'method'));
        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('gw-known-'.$this->eventId, $payment['gateway_payment_id'], 'Сохранённый внешний ID не заменён');
        self::assertSame('pending', $payment['status']);
        self::assertSame('open', $payment['review_status']);
        self::assertStringStartsWith('gateway_payment_id_conflict', (string) $payment['review_reason']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]));
    }

    #[TestDox('Повторяющиеся ожидание и review сдвигают checkpoint, поэтому ограниченные батчи доходят до более новой попытки')]
    public function testBoundedBatchesMakeProgressPastRepeatedWaitingAndReview(): void
    {
        $waitingSeats = $this->seedReservation(['Лидия']);
        [$waitingId] = $this->seedAttempt($waitingSeats, 'uncertain', null);
        $reviewSeats = $this->seedReservation(['Марк']);
        [$reviewId] = $this->seedAttempt($reviewSeats, 'pending', 'gw-missing-'.$this->eventId, offered: false);
        $laterSeats = $this->seedReservation(['Нина']);
        [$laterId, , $laterBody] = $this->seedAttempt($laterSeats, 'pending', 'gw-later-'.$this->eventId, offered: false);

        // Старые попытки с неизменным ожиданием или review не должны
        // навсегда блокировать сверку более нового платежа.
        $this->db->executeStatement("UPDATE payment SET updated_at = now() - interval '30 minutes' WHERE id = ?", [$waitingId]);
        $this->db->executeStatement("UPDATE payment SET updated_at = now() - interval '20 minutes' WHERE id = ?", [$reviewId]);
        $this->db->executeStatement("UPDATE payment SET updated_at = now() - interval '10 minutes' WHERE id = ?", [$laterId]);
        $waitingBefore = $this->updatedAt($waitingId);
        $reviewBefore = $this->updatedAt($reviewId);
        $laterBefore = $this->updatedAt($laterId);

        $this->postResponder = static function (): never {
            throw new TransportException('gateway_unavailable');
        };
        $this->gatewayDocuments['gw-later-'.$this->eventId] = $this->paymentView(
            json_decode($laterBody, true, 512, JSON_THROW_ON_ERROR),
            'gw-later-'.$this->eventId,
            'pending',
        );
        $this->getResponder = fn (string $id): MockResponse => 'gw-later-'.$this->eventId === $id
            ? $this->response($this->gatewayDocuments[$id])
            : $this->response(['error' => 'not_found'], 404);

        // Первая порция: только самая старая ожидающая попытка.
        [$firstExit, $firstOutput] = $this->runReconcile(['--once' => true, '--limit' => 1]);
        self::assertSame(0, $firstExit, $firstOutput);
        self::assertStringContainsString('waiting '.$waitingId, $firstOutput);
        self::assertSame(['POST'], array_column($this->gatewayRequests, 'method'));
        self::assertGreaterThan($waitingBefore, $this->updatedAt($waitingId), 'Повторное ожидание сдвинуло checkpoint');
        self::assertSame($laterBefore, $this->updatedAt($laterId), 'Более новая попытка ещё не тронута');
        self::assertSame('uncertain', $this->paymentSnapshot($waitingId)['status']);

        // Вторая порция: попытка с review, а не прежняя ожидающая строка.
        [$secondExit, $secondOutput] = $this->runReconcile(['--once' => true, '--limit' => 1]);
        self::assertSame(0, $secondExit, $secondOutput);
        self::assertStringContainsString('review '.$reviewId, $secondOutput);
        self::assertSame(['POST', 'GET'], array_column($this->gatewayRequests, 'method'));
        self::assertGreaterThan($reviewBefore, $this->updatedAt($reviewId), 'Повторный review сдвинул checkpoint');
        $review = $this->paymentSnapshot($reviewId);
        self::assertSame('pending', $review['status'], 'Известный факт не понижен');
        self::assertStringStartsWith('gateway_http_rejection_404', (string) $review['review_reason']);
        self::assertSame($laterBefore, $this->updatedAt($laterId), 'Более новая попытка всё ещё не тронута');

        // Третья порция: очередь доходит до более нового платежа.
        [$thirdExit, $thirdOutput] = $this->runReconcile(['--once' => true, '--limit' => 1]);
        self::assertSame(0, $thirdExit, $thirdOutput);
        self::assertStringContainsString('recovered 1', $thirdOutput);
        self::assertSame(['POST', 'GET', 'GET'], array_column($this->gatewayRequests, 'method'));
        self::assertSame('gw-later-'.$this->eventId, (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$laterId]));
        self::assertGreaterThan($laterBefore, $this->updatedAt($laterId));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]));
        self::assertSame('uncertain', $this->paymentSnapshot($waitingId)['status'], 'Ожидание осталось диагностируемым');
        self::assertNull($this->paymentSnapshot($waitingId)['gateway_payment_id']);
        self::assertStringStartsWith('gateway_http_rejection_404', (string) $this->paymentSnapshot($reviewId)['review_reason']);
    }

    #[TestDox('Непрерывная работа выдерживает --interval, а --once завершается без паузы')]
    public function testContinuousWorkHonorsTheConfiguredPauseAndOnceStaysImmediate(): void
    {
        $seatIds = $this->seedReservation(['Ольга']);
        [, , $storedBody] = $this->seedAttempt($seatIds, 'pending', 'gw-loop-'.$this->eventId);
        $this->gatewayDocuments['gw-loop-'.$this->eventId] = $this->paymentView(
            json_decode($storedBody, true, 512, JSON_THROW_ON_ERROR),
            'gw-loop-'.$this->eventId,
            'pending',
        );
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        $this->postResponder = static function (): never {
            throw new \LogicException('Known gateway id must be read, not created again.');
        };

        // Каждый цикл читает тот же незавершённый платёж: очередь не опустеет.
        $start = hrtime(true);
        [$exitCode, $output] = $this->runReconcile(['--limit' => 1, '--interval' => 1, '--batches' => 2]);
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;
        self::assertSame(0, $exitCode, $output);
        self::assertSame(2, substr_count($output, 'Payment recovery:'), 'Оба ограниченных цикла выполнили работу');
        self::assertSame(2, count($this->gatewayRequests), 'Работа не опустела между циклами');
        self::assertGreaterThanOrEqual(0.9, $elapsed, 'Пауза между рабочими циклами соблюдена');
        self::assertLessThan(10.0, $elapsed, 'Ограниченный запуск не зависает');

        $onceStart = hrtime(true);
        [$onceExit, $onceOutput] = $this->runReconcile();
        $onceElapsed = (hrtime(true) - $onceStart) / 1_000_000_000;
        self::assertSame(0, $onceExit, $onceOutput);
        self::assertSame(1, substr_count($onceOutput, 'Payment recovery:'));
        self::assertLessThan(0.9, $onceElapsed, '--once завершается сразу, без паузы');
    }

    /**
     * Создаёт платные места группы со снимком цены и исходным сроком брони.
     *
     * @param list<string> $names
     *
     * @return list<string> ID мест в порядке создания
     */
    private function seedReservation(array $names, ?string $holdExpiresAt = null): array
    {
        $deadline = $holdExpiresAt ?? $this->holdExpiresAt;
        $this->db->executeStatement(
            'UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?',
            [$deadline, $this->groupId],
        );
        $holdCreatedAt = (new \DateTimeImmutable($deadline))->sub(new \DateInterval('PT15M'))->format('Y-m-d H:i:sP');
        $seatIds = [];
        foreach ($names as $index => $name) {
            $seatId = $this->seedSeat($this->eventId, 'pay-recovery-seat-'.$index.'-'.bin2hex(random_bytes(4)).'-'.$this->eventId.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdCreatedAt' => $holdCreatedAt,
                'holdExpiresAt' => $deadline,
                'groupId' => $this->groupId,
            ]);
            $this->db->executeStatement(
                "UPDATE registration SET price_amount_minor = 9900, price_currency = 'RUB', participant_name_snapshot = ? WHERE id = ?",
                [$name, $seatId],
            );
            $seatIds[] = $seatId;
        }

        return $seatIds;
    }

    /**
     * Создаёт попытку с неизменяемым снимком и точными байтами исходного POST.
     *
     * @param list<string> $seatIds
     *
     * @return array{string, string, string} ID попытки, сохранённый ключ идемпотентности и тело POST
     */
    private function seedAttempt(
        array $seatIds,
        string $status,
        ?string $gatewayPaymentId,
        ?string $holdExpiresAt = null,
        bool $offered = true,
    ): array {
        $deadline = $holdExpiresAt ?? $this->holdExpiresAt;
        $paymentId = $this->uuid();
        $amountMinor = 9900 * count($seatIds);
        $attemptNumber = 1 + (int) $this->db->fetchOne('SELECT COALESCE(MAX(attempt_number), 0) FROM payment WHERE group_id = ?', [$this->groupId]);
        $key = 'eh-'.bin2hex(random_bytes(23));
        $body = json_encode([
            'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $this->groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => '1',
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $redirectUrl = null === $gatewayPaymentId ? null : 'http://gateway.test/pay/'.$gatewayPaymentId;

        $this->db->executeStatement(
            "INSERT INTO payment (id, group_id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                                  idempotency_key, request_body, created_at, updated_at, status, offered, review_status,
                                  gateway_payment_id, redirect_url)
             VALUES (?, ?, 1, ?, ?, ?, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), ?, ?, 'not_required', ?, ?)",
            [$paymentId, $this->groupId, $attemptNumber, $deadline, $amountMinor, $key, $body, $status, $offered ? 'true' : 'false', $gatewayPaymentId, $redirectUrl],
        );
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement(
                'INSERT INTO payment_breakdown (id, price_amount_minor, payment_id, registration_id) VALUES (gen_random_uuid(), 9900, ?, ?)',
                [$paymentId, $seatId],
            );
        }

        return [$paymentId, $key, $body];
    }

    /** @param array<string, mixed> $body */
    private function paymentView(array $body, string $id, string $status): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'paid' => 'succeeded' === $status,
            'amount' => $body['amount'],
            'refunded_amount' => ['value' => '0.00', 'currency' => $body['amount']['currency']],
            'description' => $body['description'] ?? 'test',
            'metadata' => $body['metadata'] ?? [],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$id],
            'created_at' => '2026-11-30T09:00:00.000Z',
            'expires_at' => (new \DateTimeImmutable('+1 hour'))->format('Y-m-d\TH:i:s.v\Z'),
            'test' => true,
            ...('succeeded' === $status ? ['captured_at' => $this->gatewayInstant('-2 minutes', '000001')] : []),
        ];
    }

    /** @param array<string, mixed> $document */
    private function response(array $document, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /** @param array<string, mixed> $options */
    private function requestBody(array $options): array
    {
        return json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $options */
    private function idempotencyKey(array $options): ?string
    {
        foreach ($options['headers'] as $header) {
            if (0 === strncasecmp($header, 'Idempotency-Key:', 16)) {
                return trim(substr($header, 16));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function runReconcile(array $options = ['--once' => true, '--limit' => 10]): array
    {
        return $this->runWorkerCommand(self::COMMAND, $options);
    }

    /** @return array{int, string} */
    private function runApply(): array
    {
        return $this->runWorkerCommand('app:payment:apply', ['--once' => true, '--limit' => 10]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function runWorkerCommand(string $name, array $options): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has($name), 'Команда '.$name.' зарегистрирована');
        $tester = new CommandTester($application->find($name));
        $exitCode = $tester->execute($options);

        return [$exitCode, $tester->getDisplay()];
    }

    private function session(): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            'INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval \'1 hour\')',
            [$this->authorId, hash('sha256', $token)],
        );

        return $token;
    }

    /** Служебное время для продвижения очереди, с точностью до микросекунд. */
    private function updatedAt(string $paymentId): string
    {
        return (string) $this->db->fetchOne(
            "SELECT to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') FROM payment WHERE id = ?",
            [$paymentId],
        );
    }

    /** @return array<string, mixed> */
    private function paymentSnapshot(string $paymentId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT status, offered, amount_minor::text AS amount_minor, currency, gateway_payment_id, redirect_url,
                    to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS captured_at,
                    accounted_at::text AS accounted_at, review_status, review_reason
             FROM payment WHERE id = ?",
            [$paymentId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string, string|null> сохранённые сроки попытки, группы и места */
    private function deadlineSnapshot(string $paymentId): array
    {
        return [
            'group' => (string) $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]),
            'payment' => (string) $this->db->fetchOne('SELECT hold_expires_at::text FROM payment WHERE id = ?', [$paymentId]),
            'seat' => (string) $this->db->fetchOne(
                'SELECT min(hold_expires_at)::text FROM registration WHERE id IN (SELECT registration_id FROM payment_breakdown WHERE payment_id = ?)',
                [$paymentId],
            ),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function seatSnapshot(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status, hold_expires_at::text AS hold_expires_at
             FROM registration WHERE group_id = ? ORDER BY created_at, id',
            [$this->groupId],
        );
    }

    /** Формирует подписанное уведомление о попытке оплаты. */
    private function paymentNotification(string $paymentId, string $gatewayPaymentId, string $capturedAt): string
    {
        $body = [
            'id' => 'wh-'.$this->eventId.'-'.bin2hex(random_bytes(4)),
            'type' => 'notification',
            'event' => 'payment.succeeded',
            'created_at' => '2026-11-30T09:10:00.000Z',
            'object' => [
                'id' => $gatewayPaymentId,
                'status' => 'succeeded',
                'paid' => true,
                'amount' => ['value' => '198.00', 'currency' => 'RUB'],
                'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                'description' => 'Оплата заявки — Митап',
                'metadata' => [
                    'order_id' => $this->groupId,
                    'payment_attempt_id' => $paymentId,
                    'payment_version' => '1',
                ],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
                'created_at' => '2026-11-30T09:00:00.123Z',
                'expires_at' => '2026-11-30T10:00:00.123Z',
                'captured_at' => $capturedAt,
                'test' => true,
            ],
        ];

        return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Отправляет уведомление по контракту шлюза и возвращает его ID. */
    private function deliver(string $body): string
    {
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => (string) $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, 'test_secret_change_me'),
        ], $body);
        $response = $this->client->getResponse();
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());

        return (string) $document['id'];
    }

    private function gatewayInstant(string $moment, string $fraction): string
    {
        return (new \DateTimeImmutable($moment))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s').'.'.$fraction.'Z';
    }

    private function expectedUtc(string $instant): string
    {
        return (new \DateTimeImmutable($instant))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function money(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
