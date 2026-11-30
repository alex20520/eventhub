<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Registration\CancellationRefundWindow;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Задача 3.2: единственное учитываемое списание группы и полный возврат
 * остальных успехов.
 *
 * Попытки создаёт HTTP-операция оплаты, уведомления принимает настоящий колбэк,
 * деньги и места меняет worker `app:payment:apply`. Отмена места этой задачей не
 * поставляется, поэтому её снимок записывается напрямую.
 */
#[TestDox('Выбор единственного учитываемого списания среди конкурирующих попыток')]
final class CompetingPaymentsTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string APPLY = 'app:payment:apply';
    private const string RECONCILE = 'app:payment:reconcile';
    private const string REFUND = 'app:payment:refund';
    private const int SEAT_PRICE = 9900;

    private KernelBrowser $client;
    private string $eventId;
    private string $groupId;
    private string $authorId;
    private string $token;
    private string $holdExpiresAt;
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

        $this->eventId = 'competing-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId, ['capacity' => 10, 'priceAmountMinor' => 250000, 'priceCurrency' => 'RUB']);
        $this->authorId = $this->seedUser('competing-author-'.$this->eventId.'@example.org');
        $this->userIds[] = $this->authorId;
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->holdExpiresAt = (new \DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:sP');
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?', [$this->holdExpiresAt, $this->groupId]);
        $this->token = $this->session($this->authorId);

        $this->gatewayRequests = [];
        $this->gatewayDocuments = [];
        $this->postResponder = $this->pendingGateway();
        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        $this->gateway = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $this->intercept($method, $url, $options));
        self::getContainer()->set('http_client', $this->gateway);
    }

    protected function tearDown(): void
    {
        $payments = 'SELECT p.id FROM payment p JOIN registration_group g ON g.id = p.group_id WHERE g.event_id = ?';
        $this->db->executeStatement(
            "DELETE FROM email_delivery WHERE deduplication_key IN (
                 SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?
             ) OR deduplication_key IN (
                 SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?
             )",
            [$this->eventId, $this->eventId],
        );
        $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN ('.$payments.')', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id LIKE ?', ['wh-'.$this->eventId.'-%']);
        $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN ('.$payments.')', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM payment WHERE group_id IN (SELECT id FROM registration_group WHERE event_id = ?)', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN (SELECT id FROM registration_group WHERE event_id = ?)', [$this->eventId]);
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

    /**
     * @return iterable<string, array{list<int>, bool}>
     */
    public static function deliveryOrders(): iterable
    {
        foreach (self::captureArrangements() as $arrangement => [$earlierOriginal]) {
            yield $arrangement.', первая попытка уведомлена первой' => [[1, 2], $earlierOriginal];
            yield $arrangement.', замена уведомлена первой' => [[2, 1], $earlierOriginal];
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function captureArrangements(): iterable
    {
        yield 'раньше списана первая попытка' => [true];
        yield 'раньше списана замена' => [false];
    }

    #[DataProvider('deliveryOrders')]
    #[TestDox('Из двух успешных попыток учитывается более раннее списание независимо от порядка уведомлений')]
    public function testEarlierCaptureIsAccountedInAnyDeliveryOrder(array $order, bool $earlierOriginal): void
    {
        [$original, $replacement, $cancelledSeat] = $this->twoCompetingAttempts();
        [$capturedOriginal, $capturedReplacement] = $earlierOriginal
            ? [$this->instant('-8 minutes'), $this->instant('-2 minutes')]
            : [$this->instant('-2 minutes'), $this->instant('-8 minutes')];
        $this->capture($original, $capturedOriginal);
        $this->capture($replacement, $capturedReplacement);

        $notifications = [];
        foreach ($order as $attempt) {
            $paymentId = 1 === $attempt ? $original : $replacement;
            $notifications[$paymentId] = $this->deliverSuccess($paymentId, 1 === $attempt ? $capturedOriginal : $capturedReplacement);
        }
        $this->assertSame(0, $this->runApply()[0]);

        $winner = $earlierOriginal ? $original : $replacement;
        $loser = $earlierOriginal ? $replacement : $original;
        $loserAmount = $earlierOriginal ? self::SEAT_PRICE : 2 * self::SEAT_PRICE;

        $this->assertAttempt($winner, ['status' => 'succeeded', 'accounted' => true]);
        $this->assertAttempt($loser, ['status' => 'succeeded', 'accounted' => false]);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL', [$this->groupId]), 'Учтено ровно одно списание');

        $refunds = $this->refundRows();
        self::assertCount(1, $refunds, 'Возврат назначен только избыточному платежу');
        self::assertSame($loser, $refunds[0]['payment_id']);
        self::assertSame($loserAmount, (int) $refunds[0]['amount_minor']);
        self::assertSame('payment', $refunds[0]['scope']);
        self::assertSame('excess_payment', $refunds[0]['reason']);
        self::assertSame('excess_payment:payment', $refunds[0]['share_key']);
        self::assertNull($refunds[0]['registration_id']);
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM refund WHERE payment_id = ? AND (scope <> \'payment\' OR amount_minor > (SELECT amount_minor FROM payment WHERE id = ?))',
            [$loser, $loser],
        ), 'Доли избыточного платежа отдельно не возвращаются');

        self::assertSame(['confirmed'], array_column($this->seatRows("status <> 'cancelled'"), 'status'));
        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration_history h JOIN registration r ON r.id = h.registration_id WHERE r.group_id = ?',
            [$this->groupId],
        ), 'Переход места выполнен один раз');
        self::assertSame(2, $this->confirmationJobs(), 'Одно письмо участнику и одно представителю');
        self::assertSame('cancelled', (string) $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$cancelledSeat]));

        foreach ($notifications as $paymentId => $notificationId) {
            $row = $this->inboxRow($notificationId);
            self::assertSame('processed', $row['processing_status'], 'Уведомление попытки применено: '.$paymentId);
        }
        self::assertSame($winner, $this->statusPayment()['paymentId']);
        self::assertNotNull($this->statusPayment()['accountedAt']);
        self::assertNull($this->statusDocument()['offer'], 'Ссылки на оплату больше нет');
    }

    /**
     * @return iterable<string, array{list<int>}>
     */
    public static function bothDeliveryOrders(): iterable
    {
        yield 'первая попытка уведомлена первой' => [[1, 2]];
        yield 'замена уведомлена первой' => [[2, 1]];
    }

    #[DataProvider('bothDeliveryOrders')]
    #[TestDox('При равных временах списания учитывается попытка с меньшим номером в любом порядке доставки')]
    public function testEqualCaptureInstantsChooseTheLowerAttemptNumber(array $order): void
    {
        [$original, $replacement] = $this->twoCompetingAttempts();
        $captured = $this->instant('-5 minutes');
        $this->capture($original, $captured);
        $this->capture($replacement, $captured);

        foreach ($order as $attempt) {
            $this->deliverSuccess(1 === $attempt ? $original : $replacement, $captured);
        }
        $this->assertSame(0, $this->runApply()[0]);

        $this->assertAttempt($original, ['status' => 'succeeded', 'accounted' => true, 'attempt_number' => 1]);
        $this->assertAttempt($replacement, ['status' => 'succeeded', 'accounted' => false, 'attempt_number' => 2]);
        $refunds = $this->refundRows();
        self::assertCount(1, $refunds);
        self::assertSame($replacement, $refunds[0]['payment_id']);
        self::assertSame(self::SEAT_PRICE, (int) $refunds[0]['amount_minor']);
        self::assertSame(['confirmed'], array_column($this->seatRows("status <> 'cancelled'"), 'status'));
        self::assertSame(2, $this->confirmationJobs());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownCompetitorOutcomes(): iterable
    {
        yield 'timeout при восстановлении неизвестного внешнего ID' => ['unknown_id'];
        yield 'недоступное чтение известного внешнего ID' => ['unavailable_read'];
    }

    #[DataProvider('unknownCompetitorOutcomes')]
    #[TestDox('Неизвестный исход конкурента оставляет уведомление ожидающим и не подтверждает места')]
    public function testUnknownCompetitorOutcomeKeepsEverythingWaiting(string $case): void
    {
        $seats = $this->heldSeats(['Анна', 'Борис']);
        $first = $this->seedAttempt($seats, 1, 'pending', 'gw-competing-pending-'.$this->eventId);
        if ('unknown_id' === $case) {
            $competitor = $this->seedAttempt($seats, 1, 'uncertain', null, null, offered: false);
            $this->postResponder = static function (): never {
                throw new TransportException('timeout_commit');
            };
        } else {
            $competitor = $this->seedAttempt($seats, 1, 'pending', 'gw-competing-lost-'.$this->eventId, null, offered: false);
            $this->getResponder = static function (): never {
                throw new TransportException('gateway read unavailable');
            };
        }

        $notificationId = $this->deliverSuccess($first, $this->instant('-9 minutes'));
        $this->assertSame(0, $this->runApply()[0]);

        $row = $this->inboxRow($notificationId);
        self::assertSame('received', $row['processing_status'], 'Событие сохранено и будет повторено');
        self::assertSame('deferred:competing_attempt_requires_task_3_2', $row['result']);
        self::assertNull($row['processed_at']);
        $this->assertAttempt($first, ['status' => 'pending', 'accounted' => false]);
        $this->assertAttempt($competitor, ['accounted' => false]);
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatRows(), 'status'), 'Места не подтверждены преждевременно');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]), 'Деньги не возвращены до доказанного выбора');
        self::assertSame(0, $this->confirmationJobs());

        $retry = $this->runApply()[1];
        self::assertStringContainsString('deferred', $retry);
        self::assertStringNotContainsString('applied 1', $retry);
    }

    #[TestDox('Найденный сверкой успех победителя подтверждает места только по его подписанному уведомлению')]
    public function testGatewaySuccessOfTheWinnerWaitsForItsSignedNotification(): void
    {
        $seats = $this->heldSeats(['Анна', 'Борис']);
        $original = $this->seedAttempt($seats, 1, 'pending', 'gw-competing-first-'.$this->eventId);
        $replacement = $this->seedAttempt([$seats[0]], 1, 'pending', 'gw-competing-second-'.$this->eventId, null, offered: false);
        // Уведомление более позднего списания приходит первым: победителя
        // устанавливает сверка, места подтверждает его уведомление.
        $capturedOriginal = $this->instant('-9 minutes');
        $capturedReplacement = $this->instant('-4 minutes');
        $this->capture($original, $capturedOriginal);
        $this->capture($replacement, $capturedReplacement);

        $replacementNotification = $this->deliverSuccess($replacement, $capturedReplacement);
        $this->assertSame(0, $this->runApply()[0]);

        $row = $this->inboxRow($replacementNotification);
        self::assertSame('received', $row['processing_status']);
        self::assertSame('deferred:competing_winner_notification_pending', $row['result']);
        $this->assertAttempt($original, ['status' => 'succeeded', 'accounted' => false]);
        $this->assertAttempt($replacement, ['status' => 'pending', 'accounted' => false]);
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatRows(), 'status'), 'Ответ шлюза сам места не подтверждает');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]));

        $originalNotification = $this->deliverSuccess($original, $capturedOriginal);
        $this->assertSame(0, $this->runApply()[0]);

        $this->assertAttempt($original, ['status' => 'succeeded', 'accounted' => true]);
        self::assertSame('processed', $this->inboxRow($originalNotification)['processing_status']);
        self::assertSame('processed', $this->inboxRow($replacementNotification)['processing_status'], 'Ожидавшее уведомление применено после подписанного успеха победителя');
        $refunds = $this->refundRows();
        self::assertCount(1, $refunds);
        self::assertSame($replacement, $refunds[0]['payment_id']);
        self::assertSame(self::SEAT_PRICE, (int) $refunds[0]['amount_minor']);
        self::assertSame(['confirmed', 'confirmed'], array_column($this->seatRows(), 'status'), 'Обе брони первой попытки подтверждены');
        self::assertSame(3, $this->confirmationJobs(), 'Два письма участникам и одно представителю');
    }

    #[TestDox('Внешний ID конкурента, восстановленный повтором POST, делает его победителем только по его уведомлению')]
    public function testRecoveredExternalIdRevealsTheEarlierCapture(): void
    {
        $seats = $this->heldSeats(['Анна', 'Борис']);
        $known = $this->seedAttempt($seats, 1, 'pending', 'gw-competing-known-'.$this->eventId);
        $restored = $this->seedAttempt($seats, 1, 'uncertain', null, null, offered: false);
        $storedKey = (string) $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE id = ?', [$restored]);
        $storedBody = (string) $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE id = ?", [$restored]);
        $capturedEarlier = $this->instant('-10 minutes');
        $this->postResponder = $this->gatewayAnswer('succeeded', $capturedEarlier);

        $knownNotification = $this->deliverSuccess($known, $this->instant('-2 minutes'));
        $this->assertSame(0, $this->runApply()[0]);

        $replays = array_values(array_filter(
            $this->gatewayRequests,
            static fn (array $request): bool => 'POST' === $request['method'] && str_ends_with($request['url'], '/v1/payments'),
        ));
        self::assertCount(1, $replays, 'Неизвестный внешний ID восстанавливается повтором POST');
        self::assertSame($storedKey, $replays[0]['key'], 'Повтор идёт с исходным ключом идемпотентности');
        self::assertSame($storedBody, $replays[0]['body'], 'Повтор идёт точными сохранёнными байтами');

        $row = $this->inboxRow($knownNotification);
        self::assertSame('received', $row['processing_status']);
        self::assertSame('deferred:competing_winner_notification_pending', $row['result']);
        $this->assertAttempt($restored, ['status' => 'succeeded', 'accounted' => false]);
        self::assertSame($capturedEarlier, (new \DateTimeImmutable((string) $this->db->fetchOne(
            "SELECT to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM payment WHERE id = ?",
            [$restored],
        )))->format('Y-m-d\TH:i:s.u\Z'), 'Сохранено фактическое время списания восстановленного платежа');
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatRows(), 'status'), 'Прочитанный успех места не подтверждает');
        self::assertSame([], $this->refundRows());

        $this->deliverSuccess($restored, $capturedEarlier);
        $this->assertSame(0, $this->runApply()[0]);

        $this->assertAttempt($restored, ['accounted' => true]);
        $this->assertAttempt($known, ['status' => 'succeeded', 'accounted' => false]);
        self::assertSame('processed', $this->inboxRow($knownNotification)['processing_status']);
        $refunds = $this->refundRows();
        self::assertCount(1, $refunds);
        self::assertSame($known, $refunds[0]['payment_id']);
        self::assertSame(2 * self::SEAT_PRICE, (int) $refunds[0]['amount_minor']);
        self::assertSame('excess_payment', $refunds[0]['reason']);
        self::assertSame(['confirmed', 'confirmed'], array_column($this->seatRows(), 'status'));
        self::assertSame(3, $this->confirmationJobs());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function pendingCompetitorMoments(): iterable
    {
        yield 'проверен после окончания миллисекунды победителя' => ['-3 minutes', true];
        yield 'проверен до окончания миллисекунды победителя' => ['+10 minutes', false];
    }

    #[DataProvider('pendingCompetitorMoments')]
    #[TestDox('Ожидающая попытка не блокирует оплаченную замену после своей миллисекунды и не пропускает её раньше')]
    public function testPendingCompetitorIsDecidedByItsMillisecond(string $moment, bool $applies): void
    {
        [$original, $replacement] = $this->twoCompetingAttempts();
        $captured = $this->instant($moment);
        $this->capture($original, $captured);

        $notificationId = $this->deliverSuccess($original, $captured);
        $this->assertSame(0, $this->runApply()[0]);

        $row = $this->inboxRow($notificationId);
        if (!$applies) {
            self::assertSame('received', $row['processing_status'], 'Пока миллисекунда шлюза не закончилась, выбор не фиксируется');
            self::assertSame('deferred:competing_attempt_requires_task_3_2', $row['result']);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL', [$this->groupId]));
            self::assertSame(['pending_payment'], array_column($this->seatRows("status <> 'cancelled'"), 'status'));

            return;
        }

        self::assertSame('processed', $row['processing_status']);
        $this->assertAttempt($original, ['status' => 'succeeded', 'accounted' => true]);
        $this->assertAttempt($replacement, ['status' => 'pending', 'accounted' => false], 'Незавершённая замена не переписана');
        self::assertSame([], $this->refundRows(), 'Несписанная замена не возвращается');
        self::assertSame(['confirmed'], array_column($this->seatRows("status <> 'cancelled'"), 'status'));
        self::assertSame(2, $this->confirmationJobs());
    }

    #[TestDox('Поздний успех избыточной попытки возвращается целиком без новых мест, писем и второго возврата')]
    public function testLateExcessSuccessIsRefundedWholeWithoutNewSeatsOrLetters(): void
    {
        [$original, $replacement, , ] = $this->twoCompetingAttempts();
        $capturedOriginal = $this->instant('-9 minutes');
        $capturedReplacement = $this->instant('-1 minute');
        $this->capture($original, $capturedOriginal);
        $winnerNotification = $this->deliverSuccess($original, $capturedOriginal);
        $this->assertSame(0, $this->runApply()[0]);
        $this->assertAttempt($original, ['accounted' => true]);
        self::assertSame([], $this->refundRows(), 'Пока замена не списана, возвращать нечего');

        $this->capture($replacement, $capturedReplacement);
        $lateNotification = $this->deliverSuccess($replacement, $capturedReplacement);
        $this->assertSame(0, $this->runApply()[0]);

        self::assertSame('processed', $this->inboxRow($winnerNotification)['processing_status']);
        self::assertSame('processed', $this->inboxRow($lateNotification)['processing_status']);
        $this->assertAttempt($original, ['accounted' => true], 'Победитель не переоткрывается');
        $this->assertAttempt($replacement, ['status' => 'succeeded', 'accounted' => false]);
        $refunds = $this->refundRows();
        self::assertCount(1, $refunds, 'Полный возврат избыточного платежа назначен один раз');
        self::assertSame($replacement, $refunds[0]['payment_id']);
        self::assertSame(self::SEAT_PRICE, (int) $refunds[0]['amount_minor']);
        self::assertSame('excess_payment', $refunds[0]['reason']);

        $this->deliverSuccess($replacement, $capturedReplacement);
        $this->assertSame(0, $this->runApply()[0]);
        self::assertCount(1, $this->refundRows(), 'Второй возврат не назначен');
        self::assertSame(2, $this->confirmationJobs(), 'Подтверждения избыточной оплаты не повторяются');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_history h JOIN registration r ON r.id = h.registration_id WHERE r.group_id = ?', [$this->groupId]));
    }

    #[TestDox('Полный возврат избыточного платежа исполняется один раз и не превышает списанную сумму')]
    public function testExcessRefundIsExecutedOnceAndNeverExceedsTheCapture(): void
    {
        [$original, $replacement] = $this->twoCompetingAttempts();
        $capturedOriginal = $this->instant('-9 minutes');
        $capturedReplacement = $this->instant('-1 minute');
        $this->capture($original, $capturedOriginal);
        $this->capture($replacement, $capturedReplacement);
        $this->deliverSuccess($original, $capturedOriginal);
        $this->deliverSuccess($replacement, $capturedReplacement);
        $this->assertSame(0, $this->runApply()[0]);
        $this->assertSame(0, $this->runRefunds()[0]);

        $refundPosts = array_values(array_filter($this->gatewayRequests, static fn (array $request): bool => 'POST' === $request['method'] && str_ends_with($request['url'], '/v1/refunds')));
        self::assertCount(1, $refundPosts, 'Избыточный платёж возвращается одной операцией');
        $body = json_decode($refundPosts[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('99.00', $body['amount']['value']);
        self::assertSame('RUB', $body['amount']['currency']);
        self::assertSame((string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$replacement]), $body['payment_id']);

        $this->assertRefunded($replacement, self::SEAT_PRICE);
        $this->assertRefunded($original, 0);

        $this->deliverSuccess($original, $capturedOriginal);
        $this->deliverSuccess($replacement, $capturedReplacement);
        $this->assertSame(0, $this->runApply()[0]);
        $this->assertSame(0, $this->runRefunds()[0]);
        $this->assertRefunded($replacement, self::SEAT_PRICE);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$replacement]));
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT amount_minor - COALESCE((SELECT sum(amount_minor) FROM refund WHERE payment_id = payment.id), 0) FROM payment WHERE id = ?',
            [$replacement],
        ), 'Возвращено не больше списанного');
    }

    #[TestDox('Два воркера одновременно применяют конкурирующие уведомления ровно один раз')]
    public function testConcurrentWorkersAccountExactlyOneCompetingPayment(): void
    {
        [$original, $replacement] = $this->twoCompetingAttempts();
        // Оба списания уже сохранены сверкой: воркеры соревнуются за общую
        // блокировку мероприятия и переход денег.
        $capturedOriginal = $this->instant('-9 minutes');
        $capturedReplacement = $this->instant('-1 minute');
        $this->capture($original, $capturedOriginal);
        $this->capture($replacement, $capturedReplacement);
        $this->assertSame(0, $this->runReconcile()[0]);
        $this->assertAttempt($original, ['status' => 'succeeded']);
        $this->assertAttempt($replacement, ['status' => 'succeeded']);

        $this->deliverSuccess($original, $capturedOriginal);
        $this->deliverSuccess($replacement, $capturedReplacement);
        $outputs = $this->raceTwoApplyWorkers();

        $this->assertAttempt($original, ['accounted' => true]);
        $this->assertAttempt($replacement, ['accounted' => false]);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL', [$this->groupId]));
        $refunds = $this->refundRows();
        self::assertCount(1, $refunds, 'Возврат назначен один раз: '.json_encode($outputs));
        self::assertSame($replacement, $refunds[0]['payment_id']);
        self::assertSame(self::SEAT_PRICE, (int) $refunds[0]['amount_minor']);
        self::assertSame(['confirmed'], array_column($this->seatRows("status <> 'cancelled'"), 'status'));
        self::assertSame(2, $this->confirmationJobs());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_history h JOIN registration r ON r.id = h.registration_id WHERE r.group_id = ?', [$this->groupId]));
        self::assertSame(2, (int) $this->db->fetchOne("SELECT count(*) FROM payment_webhook WHERE gateway_event_id LIKE ? AND processing_status = 'processed'", ['wh-'.$this->eventId.'-%']));
    }

    #[TestDox('Отложенный победитель применяется, когда шлюз снова отвечает')]
    public function testDeferredWinnerProgressesAfterTheGatewayRecovers(): void
    {
        [$original, $replacement] = $this->twoCompetingAttempts();
        $early = $this->instant('-9 minutes');
        $late = $this->instant('-2 minutes');
        $this->capture($original, $early);
        $this->capture($replacement, $late);
        $this->deliverSuccess($replacement, $late);
        $this->deliverSuccess($original, $early);

        $this->getResponder = static function (): never {
            throw new TransportException('temporary outage');
        };
        $this->assertSame(0, $this->runApply()[0]);
        self::assertSame(2, $this->deferredCount(), 'Обе доставки остались в inbox');

        $this->getResponder = fn (string $id): MockResponse => $this->response($this->gatewayDocuments[$id]);
        $this->assertSame(0, $this->runApply()[0]);

        $this->assertAttempt($original, ['accounted' => true], 'Восстановленный шлюз даёт ход отложенному победителю');
        $this->assertAttempt($replacement, ['accounted' => false]);
        self::assertSame(['confirmed'], array_column($this->seatRows("status <> 'cancelled'"), 'status'));
        self::assertSame(2, $this->confirmationJobs());
    }

    #[TestDox('Отложенные уведомления повторяются по очереди: неизвестная группа не держит другую')]
    public function testDeferredNotificationsTakeTurnsWithinTheLimit(): void
    {
        [$original, $replacement] = $this->twoCompetingAttempts();
        $early = $this->instant('-9 minutes');
        $late = $this->instant('-2 minutes');
        $this->capture($original, $early);
        $this->capture($replacement, $late);
        $stuck = array_flip([
            $this->gatewayPaymentId($original),
            $this->gatewayPaymentId($replacement),
        ]);

        // Вторая группа того же мероприятия: её сверка станет доступной.
        $otherGroup = $this->seedGroup($this->eventId, $this->authorId);
        $otherSeats = $this->heldSeats(['Дина'], $otherGroup);
        $otherAttempt = $this->seedAttempt($otherSeats, 1, 'pending', 'gw-competing-other-'.$this->eventId, null, true, $otherGroup);
        $otherCompetitor = $this->seedAttempt($otherSeats, 1, 'pending', 'gw-competing-peer-'.$this->eventId, null, false, $otherGroup);
        $this->capture($otherCompetitor, $late);

        $this->deliverSuccess($replacement, $late);
        $this->deliverSuccess($original, $early);
        $this->deliverSuccess($otherAttempt, $early);

        $this->getResponder = static function (): never {
            throw new TransportException('temporary outage');
        };
        for ($run = 1; $run <= 3; ++$run) {
            $before = count($this->gatewayRequests);
            $this->assertSame(0, $this->runApplyOnce()[0]);
            self::assertSame(1, count($this->gatewayRequests) - $before, 'Порция --limit=1 делает одну сверку');
        }
        self::assertSame(3, $this->deferredCount(), 'Все три доставки ждут в inbox');

        // Отвечает только конкурент второй группы: первая остаётся неизвестной.
        $this->getResponder = function (string $id) use ($stuck): MockResponse {
            if (isset($stuck[$id])) {
                throw new TransportException('gateway read unavailable');
            }

            return $this->response($this->gatewayDocuments[$id]);
        };
        for ($run = 1; $run <= 4 && null === $this->accountedAt($otherAttempt); ++$run) {
            $before = count($this->gatewayRequests);
            $this->assertSame(0, $this->runApplyOnce()[0]);
            self::assertSame(1, count($this->gatewayRequests) - $before, 'Порция --limit=1 делает одну сверку');
        }

        self::assertNotNull($this->accountedAt($otherAttempt), 'Разрешимая вторая группа получила ход');
        $this->assertAttempt($otherCompetitor, ['status' => 'succeeded', 'accounted' => false]);
        self::assertSame(self::SEAT_PRICE, (int) $this->db->fetchOne(
            'SELECT sum(amount_minor) FROM refund WHERE payment_id = ? AND reason = ?',
            [$otherCompetitor, 'excess_payment'],
        ));
        self::assertSame('confirmed', (string) $this->db->fetchOne('SELECT status FROM registration WHERE group_id = ?', [$otherGroup]), 'Места второй группы подтверждены');
        self::assertSame('pending_payment', (string) $this->db->fetchOne(
            "SELECT status FROM registration WHERE group_id = ? AND status <> 'cancelled'",
            [$this->groupId],
        ), 'Неизвестная группа места не подтверждает');
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM refund r JOIN payment p ON p.id = r.payment_id WHERE p.group_id = ?',
            [$this->groupId],
        ), 'Неизвестная группа деньги не возвращает');
        self::assertNull($this->accountedAt($original), 'Неизвестный победитель не учтён до ответа шлюза');

        // Единственная оставшаяся работа — повторное ожидание: порция не считается
        // прогрессом, поэтому постоянный воркер уходит в паузу, а не в горячий цикл.
        $before = count($this->gatewayRequests);
        [$exitCode, $output] = $this->runApplyOnce();
        self::assertSame(0, $exitCode);
        self::assertSame(1, count($this->gatewayRequests) - $before, 'Повторная сверка ограничена одной на порцию');
        self::assertStringContainsString('applied 0', $output);
        self::assertStringContainsString('deferred 1', $output);
        self::assertSame(2, $this->deferredCount(), 'Ожидание остаётся долговечным, а не failed');
    }

    /**
     * 200 за два места, затем отмена одного места и замена на 100.
     *
     * @return array{string, string, string, string} первая попытка, замена,
     *                                              отменённое место, оплачиваемое место
     */
    private function twoCompetingAttempts(): array
    {
        $seats = $this->heldSeats(['Анна', 'Борис']);
        // Мероприятие начинается меньше чем за 24 часа: отмена одного места внутри
        // окна не даёт возврата, поэтому проверка сосредоточена на выборе
        // единственного учитываемого списания, а не на деньгах отменённой доли.
        $this->db->executeStatement(
            "UPDATE event_content SET starts_at = now() + interval '1 hour' WHERE source_id = ?",
            [$this->eventId],
        );
        $this->postPayment(1, 'original-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $original = $this->data();
        self::assertSame(2 * self::SEAT_PRICE, $original['amountMinor']);

        // Отмена фиксируется снимком так же, как её сохранит команда отмены:
        // долю считает Payment по точным фактам и началу на момент отмены.
        $cancelledAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s.uP');
        $this->db->executeStatement("UPDATE registration SET status = 'cancelled', cancelled_at = ? WHERE id = ?", [$cancelledAt, $seats[1]]);
        $this->db->executeStatement(
            'INSERT INTO registration_cancellation (cancellation_id, registration_id, actor_id, cancelled_at,
                 starts_at_at_cancellation, event_source_version, refund_window)
             VALUES (gen_random_uuid(), ?, ?, ?, (SELECT starts_at FROM event_content WHERE source_id = ?), 1, ?)',
            [
                $seats[1],
                $this->authorId,
                $cancelledAt,
                $this->eventId,
                CancellationRefundWindow::between(
                    new \DateTimeImmutable($cancelledAt),
                    new \DateTimeImmutable((string) $this->db->fetchOne('SELECT starts_at::text FROM event_content WHERE source_id = ?', [$this->eventId])),
                )->value,
            ],
        );
        $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$this->groupId]);

        $this->postPayment(2, 'replacement-key');
        $this->assertJsonResponse($this->client->getResponse(), 201, 'GroupPaymentResponse');
        $replacement = $this->data();
        self::assertSame(self::SEAT_PRICE, $replacement['amountMinor']);

        return [(string) $original['paymentId'], (string) $replacement['paymentId'], $seats[1], $seats[0]];
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function heldSeats(array $names, ?string $groupId = null): array
    {
        $groupId ??= $this->groupId;
        $holdCreatedAt = (new \DateTimeImmutable($this->holdExpiresAt))
            ->sub(new \DateInterval('PT15M'))
            ->format('Y-m-d H:i:sP');
        $seatIds = [];
        foreach ($names as $index => $name) {
            $seatId = $this->seedSeat($this->eventId, 'competing-seat-'.$index.'-'.$groupId.'-'.$this->eventId.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdCreatedAt' => $holdCreatedAt,
                'holdExpiresAt' => $this->holdExpiresAt,
                'groupId' => $groupId,
            ]);
            // Одинаковое created_at иначе даёт случайный порядок мест в группе.
            $this->db->executeStatement(
                "UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB', participant_name_snapshot = ?,
                     created_at = now() - (?::int * interval '1 second') WHERE id = ?",
                [self::SEAT_PRICE, $name, count($names) - $index, $seatId],
            );
            $seatIds[] = $seatId;
        }

        return $seatIds;
    }

    /** @param list<string> $seatIds */
    private function seedAttempt(
        array $seatIds,
        int $paymentVersion,
        string $status,
        ?string $gatewayPaymentId,
        ?string $capturedAt = null,
        bool $offered = true,
        ?string $groupId = null,
    ): string {
        $groupId ??= $this->groupId;
        $paymentId = $this->uuid();
        $amountMinor = self::SEAT_PRICE * count($seatIds);
        $attemptNumber = 1 + (int) $this->db->fetchOne('SELECT COALESCE(MAX(attempt_number), 0) FROM payment WHERE group_id = ?', [$groupId]);
        $requestBody = json_encode([
            'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => (string) $paymentVersion,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->executeStatement(
            "INSERT INTO payment (id, group_id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                                  idempotency_key, request_body, created_at, updated_at, status, offered, review_status,
                                  gateway_payment_id, redirect_url, captured_at)
             VALUES (?, ?, ?, ?, ?, ?, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), ?, ?, 'not_required', ?, ?, ?)",
            [
                $paymentId,
                $groupId,
                $paymentVersion,
                $attemptNumber,
                $this->holdExpiresAt,
                $amountMinor,
                'eh-'.bin2hex(random_bytes(8)),
                $requestBody,
                $status,
                $offered ? 'true' : 'false',
                $gatewayPaymentId,
                null === $gatewayPaymentId ? null : 'http://gateway.test/pay/'.$gatewayPaymentId,
                null === $capturedAt ? null : $this->moment($capturedAt),
            ],
        );
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement(
                'INSERT INTO payment_breakdown (id, price_amount_minor, payment_id, registration_id) VALUES (gen_random_uuid(), ?, ?, ?)',
                [self::SEAT_PRICE, $paymentId, $seatId],
            );
        }
        if (null !== $gatewayPaymentId) {
            $this->gatewayDocuments[$gatewayPaymentId] = $this->paymentDocument($paymentId, $gatewayPaymentId, null === $capturedAt ? 'pending' : 'succeeded', $capturedAt);
        }

        return $paymentId;
    }

    /** Списанный платёж: уведомление и GET шлюза видят один и тот же момент. */
    private function capture(string $paymentId, string $capturedAt): void
    {
        $gatewayPaymentId = (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]);
        $this->gatewayDocuments[$gatewayPaymentId] = $this->paymentDocument($paymentId, $gatewayPaymentId, 'succeeded', $capturedAt);
    }

    /** @return array<string, mixed> */
    private function paymentDocument(string $paymentId, string $gatewayPaymentId, string $status, ?string $capturedAt): array
    {
        $facts = $this->db->fetchAssociative('SELECT amount_minor::text AS amount_minor, currency, payment_version, group_id::text AS group_id FROM payment WHERE id = ?', [$paymentId]);
        self::assertIsArray($facts);
        $document = [
            'id' => $gatewayPaymentId,
            'status' => $status,
            'paid' => 'succeeded' === $status,
            'amount' => ['value' => $this->money((int) $facts['amount_minor']), 'currency' => (string) $facts['currency']],
            'refunded_amount' => ['value' => '0.00', 'currency' => (string) $facts['currency']],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => (string) $facts['group_id'],
                'payment_attempt_id' => $paymentId,
                'payment_version' => (string) $facts['payment_version'],
            ],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
            'created_at' => '2026-11-30T09:00:00.123Z',
            'expires_at' => '2026-11-30T10:00:00.123Z',
            'test' => true,
        ];
        if ('succeeded' === $status) {
            $document['captured_at'] = $capturedAt;
        }

        return $document;
    }

    /** Подписанное уведомление об успехе попытки; возвращает id доставки. */
    private function deliverSuccess(string $paymentId, string $capturedAt): string
    {
        $facts = $this->db->fetchAssociative('SELECT amount_minor::text AS amount_minor, gateway_payment_id, payment_version, group_id::text AS group_id FROM payment WHERE id = ?', [$paymentId]);
        self::assertIsArray($facts);
        $gatewayPaymentId = (string) $facts['gateway_payment_id'];
        $body = json_encode([
            'id' => 'wh-'.$this->eventId.'-'.bin2hex(random_bytes(6)),
            'type' => 'notification',
            'event' => 'payment.succeeded',
            'created_at' => '2026-11-30T09:10:00.000Z',
            'object' => [
                'id' => $gatewayPaymentId,
                'status' => 'succeeded',
                'paid' => true,
                'amount' => ['value' => $this->money((int) $facts['amount_minor']), 'currency' => 'RUB'],
                'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                'description' => 'Оплата заявки — Митап',
                'metadata' => [
                    'order_id' => (string) $facts['group_id'],
                    'payment_attempt_id' => $paymentId,
                    'payment_version' => (string) $facts['payment_version'],
                ],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
                'created_at' => '2026-11-30T09:00:00.123Z',
                'expires_at' => '2026-11-30T10:00:00.123Z',
                'captured_at' => $capturedAt,
                'test' => true,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => (string) $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $this->gatewaySecret()),
        ], $body);
        self::assertSame(202, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return (string) $document['id'];
    }

    private function postPayment(int $paymentVersion, string $clientKey): void
    {
        $this->client->jsonRequest(
            'POST',
            '/api/v1/registration-groups/'.$this->groupId.'/payments',
            ['paymentVersion' => $paymentVersion],
            ['HTTP_IDEMPOTENCY_KEY' => $clientKey],
        );
    }

    /** @return array{int, string} */
    private function runApply(): array
    {
        return $this->runConsole(self::APPLY, ['--once' => true, '--limit' => 10]);
    }

    /** @return array{int, string} */
    private function runApplyOnce(): array
    {
        return $this->runConsole(self::APPLY, ['--once' => true, '--limit' => 1]);
    }

    /** @return array{int, string} */
    private function runReconcile(): array
    {
        return $this->runConsole(self::RECONCILE, ['--once' => true, '--limit' => 10]);
    }

    /** @return array{int, string} */
    private function runRefunds(): array
    {
        return $this->runConsole(self::REFUND, ['--once' => true, '--limit' => 10]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function runConsole(string $name, array $options): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has($name), 'Команда '.$name.' зарегистрирована');
        $tester = new CommandTester($application->find($name));

        return [$tester->execute($options), $tester->getDisplay()];
    }

    /**
     * Воркеры стартуют одновременно за барьером и действительно ждут общую
     * блокировку мероприятия.
     *
     * @return list<string>
     */
    private function raceTwoApplyWorkers(): array
    {
        $inputs = [];
        $processes = [];
        $this->db->beginTransaction();
        $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$this->eventId]);
        try {
            foreach ([1, 2] as $index) {
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/payment-apply-race.php'],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'PAYMENT_RACE_NAME' => 'competing-apply-race-'.$index],
                    $input,
                    60,
                );
                $inputs[] = $input;
                $processes[] = $process;
                $process->start();
            }
            foreach ($processes as $process) {
                self::assertTrue(
                    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')),
                    $process->getErrorOutput(),
                );
            }
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }
            $until = microtime(true) + 10;
            $waiting = 0;
            do {
                foreach ($processes as $process) {
                    $process->isRunning();
                }
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne(
                    "SELECT count(*) FROM pg_stat_activity
                     WHERE application_name IN ('competing-apply-race-1', 'competing-apply-race-2') AND wait_event_type = 'Lock'",
                );
                if (2 === $waiting) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $until);
            self::assertSame(2, $waiting, 'Оба воркера ждут блокировку мероприятия: '.implode(' | ', array_map(
                static fn (Process $process): string => $process->getOutput().' '.$process->getErrorOutput(),
                $processes,
            )));
            $this->db->commit();

            $outputs = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $outputs[] = $process->getOutput();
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

        return $outputs;
    }

    /** @param array<string, mixed> $options */
    private function intercept(string $method, string $url, array $options): MockResponse
    {
        self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
        self::assertSame(0, (int) $this->db->fetchOne(
            "SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation
             WHERE c.relname = 'event_content' AND l.pid = pg_backend_pid() AND l.mode = 'RowShareLock'",
        ), 'Шлюз нельзя вызывать под блокировкой мероприятия');
        $this->gatewayRequests[] = [
            'method' => $method,
            'url' => $url,
            'body' => (string) ($options['body'] ?? ''),
            'key' => $this->idempotencyKey($options),
        ];

        if ('POST' === $method && str_ends_with($url, '/v1/refunds')) {
            return $this->refundResponse(json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR));
        }
        if ('GET' === $method && 1 === preg_match('#/v1/refunds/([^/?]+)/?$#', $url, $matches)) {
            return $this->response($this->gatewayDocuments[$matches[1]]);
        }
        if ('POST' === $method) {
            return ($this->postResponder)($url, $options);
        }

        return ($this->getResponder)(preg_replace('#^.*/v1/payments/([^/?]+)/?$#', '$1', $url));
    }

    /** Тот же POST с тем же телом получает тот же внешний ID, как у выданного шлюза. */
    private function pendingGateway(): \Closure
    {
        return fn (string $url, array $options): MockResponse => $this->pendingGatewayResponse($options);
    }

    /** @param array<string, mixed> $options */
    private function pendingGatewayResponse(array $options): MockResponse
    {
        $body = json_decode((string) ($options['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        $id = 'gw-'.substr(hash('sha256', (string) $options['body']), 0, 12);
        $this->gatewayDocuments[$id] = [
            'id' => $id,
            'status' => 'pending',
            'paid' => false,
            'amount' => $body['amount'],
            'refunded_amount' => ['value' => '0.00', 'currency' => $body['amount']['currency']],
            'description' => $body['description'],
            'metadata' => $body['metadata'],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$id],
            'created_at' => '2026-11-30T09:00:00.123Z',
            'expires_at' => '2026-11-30T10:00:00.123Z',
            'test' => true,
        ];

        return $this->response($this->gatewayDocuments[$id]);
    }

    /** Ответ на повтор POST, когда платёж уже создан. */
    private function gatewayAnswer(string $status, ?string $capturedAt): \Closure
    {
        return function (string $url, array $options) use ($status, $capturedAt): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            $id = 'gw-'.substr(hash('sha256', (string) $options['body']), 0, 12);
            $this->gatewayDocuments[$id] = $this->paymentDocument((string) $body['metadata']['payment_attempt_id'], $id, $status, $capturedAt);

            return $this->response($this->gatewayDocuments[$id]);
        };
    }

    /** @param array<string, mixed> $body */
    private function refundResponse(array $body): MockResponse
    {
        $id = 'rf-'.substr(hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)), 0, 12);
        $this->gatewayDocuments[$id] = [
            'id' => $id,
            'payment_id' => $body['payment_id'] ?? 'gw-unknown',
            'status' => 'succeeded',
            'amount' => $body['amount'] ?? ['value' => '0.00', 'currency' => 'RUB'],
            'description' => $body['description'] ?? null,
            'created_at' => '2026-11-30T09:20:00.000Z',
        ];

        return $this->response($this->gatewayDocuments[$id]);
    }

    /** @param array<string, mixed> $document */
    private function response(array $document): MockResponse
    {
        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /**
     * Абсолютный момент шлюза в UTC: уведомление и ответ GET должны нести один
     * и тот же момент, иначе приложение увидит противоречивое списание.
     */
    private function instant(string $moment): string
    {
        return (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function moment(string $moment): string
    {
        return (new \DateTimeImmutable($moment))->format('Y-m-d H:i:s.uP');
    }

    private function money(int $amountMinor): string
    {
        return intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $document = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    /** @return array<string, mixed> */
    private function statusDocument(): array
    {
        $this->client->request('GET', '/api/v1/registration-groups/'.$this->groupId.'/payment-status');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'GroupPaymentStatusResponse');

        return $this->data();
    }

    /** @return array<string, mixed> */
    private function statusPayment(): array
    {
        $payment = $this->statusDocument()['payment'];

        return is_array($payment) ? $payment : [];
    }

    /**
     * @param list<string> $filters
     *
     * @return list<array<string, mixed>>
     */
    private function seatRows(string $filters = 'true'): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status, participant_name_snapshot FROM registration WHERE group_id = ? AND '.$filters.' ORDER BY created_at, id',
            [$this->groupId],
        );
    }

    /** @return list<array<string, mixed>> */
    private function refundRows(): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT payment_id::text AS payment_id, amount_minor::text AS amount_minor, scope, reason, share_key,
                    registration_id::text AS registration_id, status, gateway_refund_id
             FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?) ORDER BY created_at, id",
            [$this->groupId],
        );
    }

    /** @param array<string, mixed> $expected */
    private function assertAttempt(string $paymentId, array $expected, string $message = ''): void
    {
        $row = $this->db->fetchAssociative('SELECT * FROM payment WHERE id = ?', [$paymentId]);
        self::assertIsArray($row);
        if (array_key_exists('accounted', $expected)) {
            $accounted = null !== $row['accounted_at'];
            self::assertSame($expected['accounted'], $accounted, $message.' accounted_at');
            unset($expected['accounted']);
        }
        foreach ($expected as $column => $value) {
            self::assertSame($value, $row[$column], $message.' '.$column);
        }
    }

    private function assertRefunded(string $paymentId, int $amountMinor): void
    {
        self::assertSame($amountMinor, (int) $this->db->fetchOne(
            "SELECT COALESCE(sum(amount_minor), 0) FROM refund WHERE payment_id = ? AND status = 'succeeded'",
            [$paymentId],
        ), 'Подтверждённый возврат платежа '.$paymentId);
    }

    private function gatewayPaymentId(string $paymentId): string
    {
        return (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]);
    }

    private function accountedAt(string $paymentId): ?string
    {
        $value = $this->db->fetchOne('SELECT accounted_at::text FROM payment WHERE id = ?', [$paymentId]);

        return false === $value || null === $value ? null : (string) $value;
    }

    private function deferredCount(): int
    {
        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM payment_webhook
             WHERE gateway_event_id LIKE ? AND processing_status = 'received' AND result LIKE 'deferred:%'",
            ['wh-'.$this->eventId.'-%'],
        );
    }

    /** @return array<string, mixed> */
    private function inboxRow(string $notificationId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT processing_status, result, last_error, processed_at::text AS processed_at, payment_id::text AS payment_id
             FROM payment_webhook WHERE gateway_event_id = ?",
            [$notificationId],
        );
        self::assertIsArray($row, 'Уведомление '.$notificationId.' не сохранено');

        return $row;
    }

    private function confirmationJobs(): int
    {
        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM email_delivery
             WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
            [$this->eventId, $this->eventId],
        );
    }

    private function session(string $userId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$userId, hash('sha256', $token)],
        );
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);

        return $token;
    }

    private function gatewaySecret(): string
    {
        $secret = $_ENV['PAYMENT_GATEWAY_SECRET'] ?? $_SERVER['PAYMENT_GATEWAY_SECRET'] ?? getenv('PAYMENT_GATEWAY_SECRET');

        return is_string($secret) && '' !== $secret ? $secret : 'test_secret_change_me';
    }

    /** @param array<string, mixed> $options */
    private function idempotencyKey(array $options): ?string
    {
        foreach ($options['headers'] ?? [] as $header) {
            if (0 === strncasecmp($header, 'Idempotency-Key:', 16)) {
                return trim(substr($header, 16));
            }
        }

        return null;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
