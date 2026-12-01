<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\RecoverRefunds;
use App\Payment\RefundRecoveryOutcome;
use App\Registration\CancellationRefundWindow;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Возврат по отмене в долях учитываемого платежа')]
final class PaymentCancellationIntegrationTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string APPLY = 'app:payment:apply';
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';
    private const int SEAT_PRICE = 9900;

    private KernelBrowser $client;
    private string $eventId = '';
    private string $authorId = '';
    private string $groupId = '';
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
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
            $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_cancellation WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
        }
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id LIKE ?', ['wh-'.$this->eventId.'-%']);
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$userId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function windowCases(): iterable
    {
        // [момент отмены относительно начала, момент списания относительно начала, положен возврат]
        yield 'списание до отмены, больше двадцати четырёх часов до начала' => ['-25 hours', '-26 hours', true];
        yield 'списание до отмены, ровно двадцать четыре часа до начала' => ['-24 hours', '-25 hours', true];
        yield 'списание до отмены, меньше двадцати четырёх часов до начала' => ['-23 hours', '-24 hours', false];
        yield 'списание и отмена совпадают ровно за двадцать четыре часа' => ['-24 hours', '-24 hours', true];
        yield 'списание и отмена совпадают меньше чем за двадцать четыре часа' => ['-23 hours', '-23 hours', false];
    }

    #[DataProvider('windowCases')]
    #[TestDox('Списание не позднее отмены возвращает сохранённую долю по правилу 24 часов')]
    public function testCaptureAtOrBeforeCancellationFollowsTheSavedStart(
        string $cancelledOffset,
        string $capturedOffset,
        bool $refundExpected,
    ): void {
        $startsAt = $this->base()->modify('+48 hours');
        $cancelledAt = $startsAt->modify($cancelledOffset);
        $capturedAt = $startsAt->modify($capturedOffset);

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $before = $this->seatRows();
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $this->assertCancelledSeatStaysCancelled($seatIds[0], $seatIds[1], $before);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $this->assertCancelledShareRefund($paymentId, $seatIds[0], $refundExpected);

        // Основание решения — начало, сохранённое при отмене, а не текущее событие.
        self::assertSame(
            $cancelledAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            (string) $this->db->fetchOne(
                "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM registration_cancellation WHERE registration_id = ?",
                [$seatIds[0]],
            ),
            'Снимок отмены сохранён нетронутым обработкой платежа',
        );
    }

    /**
     * @return iterable<string, array{string, string, int, bool}>
     */
    public static function microsecondCases(): iterable
    {
        // [момент отмены, момент списания (от текущей секунды), часы до начала, положен возврат]
        yield 'списание .250 до отмены .750 внутри одной секунды' => ['+2 hours +750 milliseconds', '+2 hours +250 milliseconds', 25, false];
        yield 'отмена .250 до списания .750 внутри одной секунды' => ['+2 hours +250 milliseconds', '+2 hours +750 milliseconds', 25, true];
        yield 'равные моменты с дробью меньше чем за двадцать четыре часа' => ['+2 hours +750 milliseconds', '+2 hours +750 milliseconds', 25, false];
        yield 'равные моменты с дробью ровно за двадцать четыре часа' => ['+1 hour', '+1 hour', 25, true];
    }

    #[DataProvider('microsecondCases')]
    #[TestDox('Порядок фактов внутри одной секунды решают точные моменты, а не усечение')]
    public function testMicrosecondOrderDecidesWithoutTruncation(
        string $cancelledOffset,
        string $capturedOffset,
        int $startsOffsetHours,
        bool $refundExpected,
    ): void {
        $base = $this->base();
        $startsAt = $base->modify(sprintf('+%d hours', $startsOffsetHours));
        $cancelledAt = $base->modify($cancelledOffset);
        $capturedAt = $base->modify($capturedOffset);

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $before = $this->seatRows();
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $this->assertCancelledSeatStaysCancelled($seatIds[0], $seatIds[1], $before);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $this->assertCancelledShareRefund($paymentId, $seatIds[0], $refundExpected);
    }

    #[TestDox('Списание после отмены возвращает долю полностью независимо от правила 24 часов')]
    public function testCaptureAfterCancellationRefundsTheShareRegardlessOfTheWindow(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $cancelledAt = $startsAt->modify('-2 hours');
        $capturedAt = $startsAt->modify('-1 hour');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $before = $this->seatRows();
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $this->assertCancelledSeatStaysCancelled($seatIds[0], $seatIds[1], $before);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $this->assertCancelledShareRefund($paymentId, $seatIds[0], true);
        self::assertSame(
            'confirmed_1_seats_and_1_cancelled_shares',
            $this->acceptedRow($notificationId)['result'],
            'Учитываемый платёж подтверждает оставшееся место и возвращает долю отменённого',
        );

        // Повтор под новым event.id не должен дать вторых денег, истории или писем.
        $paymentBefore = $this->paymentSnapshot($paymentId);
        $refundsBefore = $this->refunds($paymentId);
        $historyBefore = $this->history();
        $jobsBefore = [$this->confirmedJobs(), $this->summaryJobCount()];

        $repeatId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        self::assertNotSame($notificationId, $repeatId, 'Повтор приходит под новым event.id');
        $this->runApply();

        self::assertSame('already_accounted', $this->acceptedRow($repeatId)['result']);
        self::assertSame($paymentBefore, $this->paymentSnapshot($paymentId), 'Учтённое списание и accounted_at не переписаны');
        self::assertSame($refundsBefore, $this->refunds($paymentId), 'Вторых возвратов нет');
        self::assertSame($historyBefore, $this->history(), 'Второй истории нет');
        self::assertSame($jobsBefore, [$this->confirmedJobs(), $this->summaryJobCount()], 'Вторых писем нет');
        self::assertSame([$paymentId], $this->accountedPaymentIds());
    }

    #[TestDox('Возврат решает начало, сохранённое при отмене, а не актуальное начало события')]
    public function testSavedStartDecidesWhenTheCurrentStartWouldDenyTheRefund(): void
    {
        $base = $this->base();
        $startsAtAtCancellation = $base->modify('+48 hours');
        $cancelledAt = $base->modify('+23 hours');
        $capturedAt = $base->modify('+22 hours');
        $currentStartsAt = $base->modify('+30 hours');

        $this->scenario($startsAtAtCancellation);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAtAtCancellation);
        $snapshotBefore = $this->cancellationSnapshot($seatIds[0]);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));
        // Перенос начала после отмены: по актуальной дате возврат был бы не положен.
        $this->db->executeStatement('UPDATE event_content SET starts_at = ? WHERE source_id = ?', [
            $currentStartsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            $this->eventId,
        ]);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(
            CancellationRefundWindow::LessThan24Hours,
            CancellationRefundWindow::between($cancelledAt, $currentStartsAt),
            'По актуальному началу возврат не положен',
        );
        self::assertSame(CancellationRefundWindow::AtOrBefore24Hours->value, $snapshotBefore['refund_window']);
        self::assertLessThan($currentStartsAt, $capturedAt, 'Списание остаётся до актуального начала');
        self::assertCancelledShareRefund($paymentId, $seatIds[0], true);
        self::assertSame($snapshotBefore, $this->cancellationSnapshot($seatIds[0]), 'Снимок отмены не переписан');
        self::assertSame('cancelled', array_column($this->seatRows(), 'status', 'id')[$seatIds[0]]);
        self::assertSame('confirmed', array_column($this->seatRows(), 'status', 'id')[$seatIds[1]]);
        self::assertSame('confirmed_1_seats_and_1_cancelled_shares', $this->acceptedRow($notificationId)['result']);
    }

    #[TestDox('Оплата прежней суммы до отмены всех мест возвращает весь отменённый состав')]
    public function testCaptureBeforeCancellingEverySeatRefundsTheWholeOldAmount(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $capturedAt = $startsAt->modify('-26 hours');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        // Первое место отменено за 24 часа до начала, второе — уже после списания.
        $this->cancelSeat($seatIds[0], $startsAt->modify('-25 hours'), $startsAt);
        $this->cancelSeat($seatIds[1], $capturedAt->modify('+30 minutes'), $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(['cancelled', 'cancelled'], array_column($this->seatRows(), 'status'), 'Отменённые места не восстанавливаются');
        self::assertCount(0, $this->history(), 'Ни одно место не подтверждено');
        self::assertSame(0, $this->jobCount(), 'Подтверждений отменённым местам нет');
        self::assertSame('no_seats_confirmed_and_2_cancelled_shares', $this->acceptedRow($notificationId)['result']);

        $refunds = $this->refunds($paymentId);
        self::assertCount(2, $refunds, 'Возвращена доля каждого отменённого места');
        self::assertSame(['cancelled_share', 'cancelled_share'], array_column($refunds, 'reason'));
        $refunded = array_sum(array_map('intval', array_column($refunds, 'amount_minor')));
        self::assertSame($this->paymentAmountMinor($paymentId), $refunded, 'Возвращена вся списанная сумма без остатка');
        self::assertSame(2 * self::SEAT_PRICE, $refunded);
    }

    #[TestDox('Списание после отмены всех мест внутри 24 часов возвращает обе доли')]
    public function testCaptureAfterEveryCancellationRefundsAllCancelledShares(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $capturedAt = $startsAt->modify('-20 hours');
        $firstCancelledAt = $startsAt->modify('-21 hours');
        $secondCancelledAt = $startsAt->modify('-20 hours -30 minutes');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $firstCancelledAt, $startsAt);
        $this->cancelSeat($seatIds[1], $secondCancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(
            CancellationRefundWindow::LessThan24Hours,
            CancellationRefundWindow::between($secondCancelledAt, $startsAt),
            'Правило 24 часов само по себе возврата не даёт',
        );
        self::assertSame(['cancelled', 'cancelled'], array_column($this->seatRows(), 'status'), 'Отменённые места не восстанавливаются');
        self::assertCount(0, $this->history(), 'Ни одно место не подтверждено');
        self::assertSame(0, $this->jobCount(), 'Подтверждений отменённым местам нет');
        self::assertSame('no_seats_confirmed_and_2_cancelled_shares', $this->acceptedRow($notificationId)['result']);

        $refunds = $this->refunds($paymentId);
        self::assertCount(2, $refunds, 'Возвращена доля каждого отменённого места');
        self::assertSame(['cancelled_share', 'cancelled_share'], array_column($refunds, 'reason'));
        self::assertSame(
            array_sum(array_map('intval', array_column($refunds, 'amount_minor'))),
            $this->paymentAmountMinor($paymentId),
            'Списание после каждой отмены возвращается полностью',
        );
    }

    /** @return iterable<string, array{int, string}> */
    public static function oldLinkCases(): iterable
    {
        yield 'часть мест, больше 24 часов' => [1, '+25 hours'];
        yield 'часть мест, меньше 24 часов' => [1, '+2 hours'];
        yield 'все места, меньше 24 часов' => [2, '+2 hours'];
    }

    #[DataProvider('oldLinkCases')]
    #[TestDox('Оплата выданной до HTTP-отмены ссылки возвращает отменённые доли исходному плательщику')]
    public function testOldLinkCaptureAfterCancellationRefundsThePayer(int $cancelledCount, string $startOffset): void
    {
        $this->scenario($this->base()->modify($startOffset));
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $seatsBefore = $this->seatRows();
        $deadline = $seatsBefore[0]['hold_expires_at'];
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$deadline, $this->groupId]);
        $authorToken = $this->sessionToken($this->authorId);
        $colleagueId = $this->seedUser('cancel-seat-0-'.$this->eventId.'@example.org');
        $this->userIds[] = $colleagueId;
        $colleagueToken = $this->sessionToken($colleagueId);
        self::assertNotSame($this->authorId, $colleagueId);

        $gatewayPaymentId = 'gw-old-link-'.$this->eventId;
        $refundDocuments = [];
        $refundPosts = [];
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options) use ($gatewayPaymentId, &$refundDocuments, &$refundPosts): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Внешняя операция выполняется после commit');
            $body = 'POST' === $method ? json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR) : [];
            if ('POST' === $method && str_ends_with($url, '/v1/payments')) {
                self::assertSame(['value' => '198.00', 'currency' => 'RUB'], $body['amount']);
                $document = [
                    'id' => $gatewayPaymentId, 'status' => 'pending', 'paid' => false,
                    'amount' => $body['amount'], 'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                    'description' => $body['description'], 'metadata' => $body['metadata'],
                    'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
                    'created_at' => '2026-11-30T09:00:00Z', 'expires_at' => '2026-11-30T10:00:00Z', 'test' => true,
                ];
            } elseif ('POST' === $method && str_ends_with($url, '/v1/refunds')) {
                self::assertSame($gatewayPaymentId, $body['payment_id'], 'Возврат идёт на исходный платёж автора, а не исполнителю отмены');
                self::assertSame(['value' => '99.00', 'currency' => 'RUB'], $body['amount']);
                $refundPosts[] = $body;
                $id = 'gw-refund-'.count($refundPosts);
                $document = $refundDocuments[$id] = [
                    'id' => $id, 'payment_id' => $body['payment_id'], 'status' => 'succeeded',
                    'amount' => $body['amount'], 'description' => $body['description'], 'created_at' => '2026-11-30T09:00:00Z',
                ];
            } else {
                self::assertSame('GET', $method);
                $document = $refundDocuments[basename($url)];
            }

            return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$authorToken);
        $this->client->jsonRequest('POST', '/api/v1/registration-groups/'.$this->groupId.'/payments', ['paymentVersion' => 1]);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $offer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('http://gateway.test/pay/'.$gatewayPaymentId, $offer['redirectUrl']);
        $paymentId = $offer['paymentId'];

        foreach (array_slice($seatIds, 0, $cancelledCount) as $index => $seatId) {
            $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.(0 === $index ? $colleagueToken : $authorToken));
            $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation');
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        }
        self::assertSame($colleagueId, $this->db->fetchOne('SELECT actor_id FROM registration_cancellation WHERE registration_id = ?', [$seatIds[0]]));
        self::assertSame(0, $this->refundCount($paymentId), 'До факта списания возврата нет');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$authorToken);
        $this->client->request('GET', '/api/v1/registration-groups/'.$this->groupId.'/payment-status');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $status = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($status['offer'], 'Старая ссылка снята с предложения');
        self::assertSame((2 - $cancelledCount) * self::SEAT_PRICE, $status['amountMinor']);

        // Шлюз всё ещё может списать прежнюю сумму по уже открытой ссылке.
        $lastCancellation = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT MAX(cancelled_at) FROM registration_cancellation WHERE registration_id IN (SELECT id FROM registration WHERE group_id = ?)', [$this->groupId]));
        $capturedAt = new \DateTimeImmutable($lastCancellation->modify('+1 second')->format('Y-m-d\TH:i:s.vP'));
        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        [$exitCode, $output] = $this->runApply();
        self::assertSame(0, $exitCode, $output);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $refunds = $this->refunds($paymentId);
        self::assertCount($cancelledCount, $refunds);
        self::assertEqualsCanonicalizing(array_slice($seatIds, 0, $cancelledCount), array_column($refunds, 'registration_id'));
        self::assertSame(array_fill(0, $cancelledCount, 'cancelled_share'), array_column($refunds, 'reason'));
        self::assertSame(array_fill(0, $cancelledCount, (string) self::SEAT_PRICE), array_column($refunds, 'amount_minor'));

        $results = self::getContainer()->get(RecoverRefunds::class)->recover(10);
        self::assertCount($cancelledCount, $results);
        foreach ($results as $result) {
            self::assertSame(RefundRecoveryOutcome::Recovered, $result->outcome);
        }
        self::assertCount($cancelledCount, $refundPosts);
        self::assertSame(array_fill(0, $cancelledCount, 'succeeded'), array_column($this->refunds($paymentId), 'status'));
        self::assertSame(
            1 === $cancelledCount ? ['cancelled', 'confirmed'] : ['cancelled', 'cancelled'],
            array_column($this->seatRows(), 'status'),
        );
        self::assertSame(array_column($seatsBefore, 'price_amount_minor'), array_column($this->seatRows(), 'price_amount_minor'));
        self::assertSame(array_column($seatsBefore, 'hold_expires_at'), array_column($this->seatRows(), 'hold_expires_at'));
        self::assertSame($deadline, $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]));
        self::assertSame($deadline, $this->db->fetchOne('SELECT hold_expires_at::text FROM payment WHERE id = ?', [$paymentId]));
    }

    private function sessionToken(string $userId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$userId, hash('sha256', $token)],
        );

        return $token;
    }

    #[TestDox('Избыточный успех возвращается целиком и не складывается с возвратами долей')]
    public function testExcessSuccessIsRefundedWholeWithoutDuplicatingSeatShares(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $firstCapturedAt = $startsAt->modify('-26 hours');
        $secondCapturedAt = $startsAt->modify('-25 hours');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $startsAt->modify('-27 hours'), $startsAt);
        [$accountedId, $accountedGatewayId] = $this->seedAttempt(
            $seatIds,
            new \DateTimeImmutable('+10 minutes'),
            status: 'succeeded',
            capturedAt: $firstCapturedAt,
        );
        [$excessId, $excessGatewayId] = $this->seedAttempt(
            $seatIds,
            new \DateTimeImmutable('+10 minutes'),
            status: 'succeeded',
            capturedAt: $secondCapturedAt,
        );

        $this->deliverSuccess($accountedId, $accountedGatewayId, $firstCapturedAt);
        $this->runApply();

        self::assertSame(['cancelled', 'confirmed'], array_column($this->seatRows(), 'status'));
        self::assertSame([$accountedId], $this->accountedPaymentIds());
        self::assertSame(['cancelled_share'], array_column($this->refunds($accountedId), 'reason'), 'Учитываемый платёж вернул только долю отменённого места');

        $excessRefunds = $this->refunds($excessId);
        self::assertCount(1, $excessRefunds, 'Доли избыточного платежа не возвращаются отдельно');
        self::assertSame('excess_payment', $excessRefunds[0]['reason']);
        self::assertSame('payment', $excessRefunds[0]['scope']);
        self::assertSame($this->paymentAmountMinor($excessId), (int) $excessRefunds[0]['amount_minor']);
        self::assertSame(
            self::SEAT_PRICE + $this->paymentAmountMinor($excessId),
            (int) $this->db->fetchOne('SELECT COALESCE(sum(amount_minor), 0)::text FROM refund WHERE payment_id IN (?, ?)', [$accountedId, $excessId]),
            'Возвраты не превышают списанное по каждому платежу',
        );

        $repeatId = $this->deliverSuccess($excessId, $excessGatewayId, $secondCapturedAt, 1);
        $this->runApply();

        self::assertSame(['cancelled_share'], array_column($this->refunds($accountedId), 'reason'));
        self::assertCount(1, $this->refunds($excessId), 'Повтор избыточного успеха не создаёт второй возврат');
        self::assertSame([$accountedId], $this->accountedPaymentIds(), 'Учитываемое списание не подменяется');
        self::assertSame('refund_reserved_excess_payment', $this->acceptedRow($repeatId)['result']);
    }

    #[TestDox('Отменённое место без снимка отмены не превращается в догадку о деньгах')]
    public function testCancelledSeatWithoutSnapshotIsDiagnosedInsteadOfRefunded(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $capturedAt = $startsAt->modify('-26 hours');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $startsAt->modify('-27 hours'), $startsAt);
        $this->db->executeStatement('DELETE FROM registration_cancellation WHERE registration_id = ?', [$seatIds[0]]);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));
        $before = $this->paymentSnapshot($paymentId);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        [$exitCode, $output] = $this->runApply();

        self::assertSame(1, $exitCode, $output);
        self::assertSame($before, $this->paymentSnapshot($paymentId), 'Списание не учтено без основания возврата');
        self::assertSame(0, $this->refundCount($paymentId));
        self::assertSame([], $this->history(), 'Места не подтверждены частично');
        self::assertSame(0, $this->jobCount());
        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('failed', $accepted['processing_status']);
        self::assertSame('cancellation_snapshot_missing', $accepted['last_error']);
    }

    private function scenario(\DateTimeImmutable $startsAt): void
    {
        $this->eventId = 'cancel-'.bin2hex(random_bytes(5));
        $this->eventIds[] = $this->eventId;
        $this->seedEvent($this->eventId, [
            'capacity' => 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            'startsAt' => $startsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
        ]);
        $this->authorId = $this->seedUser('cancel-author-'.$this->eventId.'@example.org');
        $this->userIds[] = $this->authorId;
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
    }

    private function base(): \DateTimeImmutable
    {
        $now = new \DateTimeImmutable();

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }

    /** @return list<string> */
    private function heldSeats(array $names): array
    {
        $holdExpiresAt = new \DateTimeImmutable('+10 minutes');
        $ids = [];
        foreach ($names as $index => $name) {
            $id = $this->uuid();
            $email = 'cancel-seat-'.$index.'-'.$this->eventId.'@example.org';
            $this->db->executeStatement(
                'INSERT INTO registration (id, event_id, group_id, created_by, normalized_email, participant_email_snapshot,
                     participant_name_snapshot, status, price_amount_minor, price_currency, hold_created_at, hold_expires_at,
                     confirmed_at, cancelled_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?)',
                [
                    $id,
                    $this->eventId,
                    $this->groupId,
                    $this->authorId,
                    strtolower(trim($email)),
                    $email,
                    $name,
                    'pending_payment',
                    self::SEAT_PRICE,
                    'RUB',
                    $holdExpiresAt->modify('-15 minutes')->format('Y-m-d H:i:sP'),
                    $holdExpiresAt->format('Y-m-d H:i:sP'),
                    (new \DateTimeImmutable('-20 minutes'))->modify('+'.$index.' seconds')->format('Y-m-d H:i:sP'),
                    (new \DateTimeImmutable('-20 minutes'))->modify('+'.$index.' seconds')->format('Y-m-d H:i:sP'),
                ],
            );
            $ids[] = $id;
        }

        return $ids;
    }

    /** Принятая отмена: освобождение места, снимок фактов и новая версия состава. */
    private function cancelSeat(string $seatId, \DateTimeImmutable $cancelledAt, \DateTimeImmutable $startsAtAtCancellation): void
    {
        $this->db->executeStatement(
            "UPDATE registration SET status = 'cancelled', cancelled_at = ?, hold_created_at = NULL, hold_expires_at = NULL WHERE id = ?",
            [$this->exact($cancelledAt), $seatId],
        );
        $this->db->executeStatement(
            'INSERT INTO registration_cancellation (cancellation_id, registration_id, actor_id, cancelled_at,
                 starts_at_at_cancellation, event_source_version, refund_window)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?)',
            [
                $seatId,
                $this->authorId,
                $this->exact($cancelledAt),
                $startsAtAtCancellation->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
                (int) $this->db->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$this->eventId]),
                CancellationRefundWindow::between($cancelledAt, $startsAtAtCancellation)->value,
            ],
        );
        $this->db->executeStatement('UPDATE registration_group SET payment_version = payment_version + 1 WHERE id = ?', [$this->groupId]);
    }

    /** @return array{string, string} */
    private function seedAttempt(
        array $seatIds,
        \DateTimeImmutable $holdExpiresAt,
        int $paymentVersion = 1,
        string $status = 'pending',
        ?\DateTimeImmutable $capturedAt = null,
    ): array {
        $paymentId = $this->uuid();
        $gatewayPaymentId = 'gw-cancel-'.$this->eventId.'-'.bin2hex(random_bytes(4));
        $amountMinor = self::SEAT_PRICE * count($seatIds);
        $attemptNumber = 1 + (int) $this->db->fetchOne('SELECT COALESCE(MAX(attempt_number), 0) FROM payment WHERE group_id = ?', [$this->groupId]);
        $requestBody = json_encode([
            'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $this->groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => (string) $paymentVersion,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->executeStatement(
            "INSERT INTO payment (id, group_id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                                  idempotency_key, request_body, created_at, updated_at, status, offered, review_status,
                                  gateway_payment_id, redirect_url, captured_at)
             VALUES (?, ?, ?, ?, ?, ?, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), ?, false, 'not_required', ?, ?, ?)",
            [
                $paymentId,
                $this->groupId,
                $paymentVersion,
                $attemptNumber,
                $holdExpiresAt->format('Y-m-d H:i:sP'),
                $amountMinor,
                'eh-cancel-'.bin2hex(random_bytes(8)),
                $requestBody,
                $status,
                $gatewayPaymentId,
                'http://gateway.test/pay/'.$gatewayPaymentId,
                null === $capturedAt ? null : $this->exact($capturedAt),
            ],
        );
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement(
                'INSERT INTO payment_breakdown (id, price_amount_minor, payment_id, registration_id) VALUES (gen_random_uuid(), ?, ?, ?)',
                [self::SEAT_PRICE, $paymentId, $seatId],
            );
        }

        return [$paymentId, $gatewayPaymentId];
    }

    private function deliverSuccess(
        string $paymentId,
        string $gatewayPaymentId,
        \DateTimeImmutable $capturedAt,
        int $paymentVersion = 1,
    ): string {
        $amountMinor = $this->paymentAmountMinor($paymentId);
        $body = json_encode([
            'id' => 'wh-'.$this->eventId.'-'.bin2hex(random_bytes(4)),
            'type' => 'notification',
            'event' => 'payment.succeeded',
            'created_at' => '2026-11-30T09:10:00.000Z',
            'object' => [
                'id' => $gatewayPaymentId,
                'status' => 'succeeded',
                'paid' => true,
                'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
                'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                'description' => 'Оплата заявки — Митап',
                'metadata' => [
                    'order_id' => $this->groupId,
                    'payment_attempt_id' => $paymentId,
                    'payment_version' => (string) $paymentVersion,
                ],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
                'created_at' => '2026-11-30T09:00:00.123Z',
                'expires_at' => '2026-11-30T10:00:00.123Z',
                'captured_at' => $capturedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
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

    /** @return array{int, string} */
    private function runApply(): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::APPLY), 'Команда воркера зарегистрирована');
        $tester = new CommandTester($application->find(self::APPLY));
        $exitCode = $tester->execute(['--once' => true, '--limit' => 10]);

        return [$exitCode, $tester->getDisplay()];
    }

    private function assertCancelledSeatStaysCancelled(string $cancelledId, string $remainingId, array $before): void
    {
        $after = array_column($this->seatRows(), 'status', 'id');
        self::assertSame('cancelled', $after[$cancelledId], 'Отменённое место не восстанавливается');
        self::assertSame('confirmed', $after[$remainingId], 'Оставшееся место подтверждено');

        $holds = array_column($this->seatRows(), 'hold_expires_at', 'id');
        self::assertSame(array_column($before, 'hold_expires_at', 'id')[$remainingId], $holds[$remainingId], 'Исходный срок брони сохранён');
        self::assertSame(
            array_column($before, 'hold_created_at', 'id')[$remainingId],
            array_column($this->seatRows(), 'hold_created_at', 'id')[$remainingId],
            'Факты брони не переписаны',
        );

        self::assertSame([['from' => 'pending_payment', 'to' => 'confirmed']], $this->history(), 'Подтверждено только оставшееся место');
        self::assertCount(1, $this->confirmedJobs(), 'Письмо о подтверждении получил только оставшийся участник');
        self::assertSame(1, $this->summaryJobCount());
    }

    private function assertPaymentKeepsTheOldAmount(string $paymentId, \DateTimeImmutable $capturedAt, string $notificationId): void
    {
        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $payment['status']);
        self::assertNotNull($payment['accounted_at'], 'Списание учтено один раз');
        self::assertSame(
            $capturedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            $payment['captured_at'],
            'Точное время списания сохранено',
        );
        self::assertSame((string) (2 * self::SEAT_PRICE), $payment['amount_minor'], 'Списана прежняя сумма заявки');
        self::assertNotSame('', (string) $this->acceptedRow($notificationId)['payment_id'], 'Уведомление связано с попыткой');
    }

    private function assertCancelledShareRefund(string $paymentId, string $cancelledSeatId, bool $expected): void
    {
        $refunds = $this->refunds($paymentId);
        if (!$expected) {
            self::assertSame([], $refunds, 'Внутри 24 часов возврат не назначается');

            return;
        }

        self::assertCount(1, $refunds, 'Возвращена доля отменённого места');
        self::assertSame('cancelled_share', $refunds[0]['reason']);
        self::assertSame('seat', $refunds[0]['scope']);
        self::assertSame($cancelledSeatId, $refunds[0]['registration_id']);
        self::assertSame((string) self::SEAT_PRICE, $refunds[0]['amount_minor'], 'Возвращается сохранённая доля, а не текущая цена события');
        self::assertSame('reserved', $refunds[0]['status'], 'Возврат назначен плательщику исходного платежа');
    }

    private function seatRows(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status, price_amount_minor::text AS price_amount_minor,
                    hold_created_at::text AS hold_created_at, hold_expires_at::text AS hold_expires_at,
                    confirmed_at::text AS confirmed_at, cancelled_at::text AS cancelled_at
             FROM registration WHERE group_id = ? ORDER BY created_at, id',
            [$this->groupId],
        );
    }

    private function paymentSnapshot(string $paymentId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT status, offered, amount_minor::text AS amount_minor,
                    to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS captured_at,
                    accounted_at::text AS accounted_at, review_status, review_reason
             FROM payment WHERE id = ?",
            [$paymentId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @return array{cancelled_at: string, starts_at_at_cancellation: string, refund_window: string} */
    private function cancellationSnapshot(string $seatId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS cancelled_at,
                    to_char(starts_at_at_cancellation AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS starts_at_at_cancellation,
                    refund_window
             FROM registration_cancellation WHERE registration_id = ?",
            [$seatId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function paymentAmountMinor(string $paymentId): int
    {
        return (int) $this->db->fetchOne('SELECT amount_minor::text FROM payment WHERE id = ?', [$paymentId]);
    }

    /** @return list<string> */
    private function accountedPaymentIds(): array
    {
        return array_map('strval', $this->db->fetchFirstColumn(
            'SELECT id::text FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL ORDER BY attempt_number',
            [$this->groupId],
        ));
    }

    private function history(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT h.from_status, h.to_status FROM registration_history h
             JOIN registration r ON r.id = h.registration_id
             WHERE r.group_id = ? ORDER BY h.occurred_at, h.registration_id',
            [$this->groupId],
        );

        return array_map(static fn (array $row): array => ['from' => (string) $row['from_status'], 'to' => (string) $row['to_status']], $rows);
    }

    private function confirmedJobs(): array
    {
        return $this->db->fetchFirstColumn(
            "SELECT deduplication_key FROM email_delivery
             WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
             ORDER BY deduplication_key",
            [$this->eventId],
        );
    }

    private function summaryJobCount(): int
    {
        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM email_delivery WHERE deduplication_key = ?",
            ['registration-group:'.$this->groupId.':summary'],
        );
    }

    private function jobCount(): int
    {
        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM email_delivery
             WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
            [$this->eventId, $this->eventId],
        );
    }

    private function refundCount(string $paymentId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]);
    }

    private function refunds(string $paymentId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT reason, scope, amount_minor::text AS amount_minor, registration_id::text AS registration_id,
                    share_key, status
             FROM refund WHERE payment_id = ? ORDER BY share_key',
            [$paymentId],
        );
    }

    /** @return array<string, mixed> */
    private function acceptedRow(string $notificationId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT processing_status, result, last_error, processed_at::text AS processed_at, payment_id::text AS payment_id
             FROM payment_webhook WHERE gateway_event_id = ?",
            [$notificationId],
        );
        self::assertIsArray($row, 'Уведомление '.$notificationId.' не сохранено');

        return $row;
    }

    private function exact(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }

    private function money(int $amountMinor): string
    {
        return intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function gatewaySecret(): string
    {
        $secret = $_ENV['PAYMENT_GATEWAY_SECRET'] ?? $_SERVER['PAYMENT_GATEWAY_SECRET'] ?? getenv('PAYMENT_GATEWAY_SECRET');

        return is_string($secret) && '' !== $secret ? $secret : self::DEFAULT_GATEWAY_SECRET;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
