<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Doctrine\Platform\TimestampPrecisionPlatform;
use App\Identity\Participant;
use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
use App\Payment\RefundSettlement;
use App\Payment\ReserveRefundIntent;
use App\Payment\SettleRefund;
use App\Registration\Entity\Registration;
use App\Registration\CancelRegistration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\GetMyRegistration;
use App\Registration\GetMyRegistrationGroup;
use App\Registration\ListMyRegistrations;
use App\Registration\ReadRegistrationActions;
use App\Registration\RegistrationAccess;
use App\Registration\Repository\MyRegistrationRepository;
use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\MailerInterface;

#[TestDox('Действия и точный прогноз отмены в трёх персональных GET')]
final class RegistrationActionsApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private RegistrationActionsConnection $clock;
    private string $eventId;
    private string $email;
    private string $authorId;
    private string $groupId;
    private string $seatId;
    private string $siblingId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->eventId = 'actions-'.bin2hex(random_bytes(6));
        $this->email = $this->eventId.'@example.org';
        $this->seedEvent($this->eventId, ['startsAt' => '2030-01-16 12:00:00+00']);
        $this->authorId = $this->seedUser('author-'.$this->email);
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->seatId = $this->seedSeat($this->eventId, $this->email, $this->authorId, ['groupId' => $this->groupId]);
        $this->siblingId = $this->seedSeat($this->eventId, 'private-'.$this->email, $this->authorId, ['groupId' => $this->groupId]);

        // Подменяем только clock_timestamp проекций; HTTP, права, SQL и факты
        // оплаты остаются настоящими, без ожидания произвольных задержек.
        $connection = DriverManager::getConnection(array_replace($this->db->getParams(), [
            'wrapperClass' => RegistrationActionsConnection::class,
        ]), $this->db->getConfiguration());
        self::assertInstanceOf(RegistrationActionsConnection::class, $connection);
        $this->clock = $connection;
        $manager = new EntityManager($connection, self::getContainer()->get(EntityManagerInterface::class)->getConfiguration());
        $repository = new MyRegistrationRepository($manager);
        $actions = self::getContainer()->get(ReadRegistrationActions::class);
        $access = self::getContainer()->get(RegistrationAccess::class);
        self::getContainer()->set(GetMyRegistration::class, new GetMyRegistration($repository, $access, $actions));
        self::getContainer()->set(ListMyRegistrations::class, new ListMyRegistrations($repository, $actions));
        self::getContainer()->set(GetMyRegistrationGroup::class, new GetMyRegistrationGroup($repository, $access, $actions));
        self::getContainer()->set('http_client', new MockHttpClient(static fn () => throw new \LogicException('Preview не вызывает шлюз.')));
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        self::getContainer()->set('mailer', $mailer);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->clock)) {
                $this->clock->close();
            }
            if (isset($this->groupId)) {
                self::getContainer()->get(EntityManagerInterface::class)->clear();
                $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
                $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
                $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
                $this->db->executeStatement('DELETE FROM payment WHERE group_id = ?', [$this->groupId]);
                $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->eventId]);
                $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
                $this->db->executeStatement('DELETE FROM identity_user WHERE normalized_email LIKE ?', ['%'.$this->email]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function paidInstants(): iterable
    {
        yield 'микросекунда до 24 часов' => ['2030-01-15 11:59:59.999999+00', '2030-01-14 12:00:00+00', 'full_refund'];
        yield 'ровно 24 часа, списание совпадает с preview' => ['2030-01-15 12:00:00.000000+00', '2030-01-15 12:00:00.000000+00', 'full_refund'];
        yield 'микросекунда после 24 часов' => ['2030-01-15 12:00:00.000001+00', '2030-01-14 12:00:00+00', 'no_refund'];
        yield 'списание .250 перед preview .750, усечение дало бы полный возврат' => ['2030-01-15 12:00:00.750000+00', '2030-01-15 12:00:00.250000+00', 'no_refund'];
        yield 'равенство с ненулевой дробью внутри 24 часов' => ['2030-01-15 12:00:00.250000+00', '2030-01-15 12:00:00.250000+00', 'no_refund'];
        yield 'факт списания после точного preview использует правило позднего списания' => ['2030-01-15 12:00:00.250000+00', '2030-01-15 12:00:00.750000+00', 'full_refund'];
    }

    #[DataProvider('paidInstants')]
    public function testAccountedShareUsesThePreciseRefundPolicy(string $now, string $capture, string $status): void
    {
        $this->clock->now = $now;
        $this->paidSeat();
        $amount = 9007199254740993;
        $this->seedAttempt('succeeded', $capture, true, $amount);
        $this->db->executeStatement("UPDATE event_content SET price_amount_minor = 777, price_currency = 'RUB', published = false WHERE source_id = ?", [$this->eventId]);
        $expected = [
            'status' => $status, 'reason' => 'no_refund' === $status ? 'less_than_24_hours' : null,
            'amountMinor' => 'full_refund' === $status ? (string) $amount : 0, 'currency' => 'RUB',
        ];
        foreach ($this->allReads() as $seat) {
            self::assertSame(['allowed' => true, 'reason' => null, 'cutoffAt' => '2030-01-16T11:45:00.000000+00:00', 'financialConsequence' => $expected], $seat['actions']['cancel']);
            self::assertSame(100, $seat['amountMinor'], 'Цена места не заменяется ценой события или долей фактической попытки.');
            self::assertFalse(isset($seat['actions']['pay']), 'Продолжение оплаты относится к 1.7.');
        }
    }

    public static function operationStates(): iterable
    {
        yield 'бесплатное место' => [false, null, false, 'not_required', 'free_seat'];
        yield 'без попытки оплаты' => [true, null, false, 'not_required', 'unpaid'];
        yield 'достоверный отказ' => [true, 'failed', false, 'not_required', 'unpaid'];
        yield 'истёкшая попытка' => [true, 'expired', false, 'not_required', 'unpaid'];
        foreach (['created', 'uncertain', 'pending', 'succeeded'] as $status) {
            yield $status => [true, $status, false, 'awaiting_reconciliation', null];
        }
        yield 'подписанный успех после отказа ещё не применён' => [true, 'failed', true, 'awaiting_reconciliation', null];
        yield 'неучтённый факт списания не скрывается статусом отказа' => [true, 'failed', false, 'awaiting_reconciliation', null, '2030-01-15 11:00:00+00'];
        yield 'открытая сверка не означает достоверный отказ' => [true, 'failed', false, 'awaiting_reconciliation', null, null, 'open'];
    }

    public static function snapshotReads(): iterable
    {
        foreach (['list', 'details', 'group'] as $view) {
            yield $view.' без внешней транзакции' => [$view, false];
            yield $view.' внутри READ COMMITTED' => [$view, true];
        }
    }

    #[DataProvider('snapshotReads')]
    public function testConcurrentCancellationDoesNotMixResponseSnapshots(string $view, bool $outerTransaction): void
    {
        $this->paidSeat();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $paymentId = $this->seedAttempt('created');
        $at = new \DateTimeImmutable($this->db->fetchOne('SELECT clock_timestamp()'));
        $payment = $manager->find(Payment::class, $paymentId);
        $payment->applySignedSuccess('snapshot-'.$paymentId, $at->modify('-1 minute'), $at, $at);
        $payment->markAccounted($at);
        $manager->flush();
        $this->clock->now = $at->format('Y-m-d H:i:s.uP');
        $this->authenticate('group' === $view ? 'author-'.$this->email : $this->email);
        $path = match ($view) {
            'list' => '/api/v1/ru/me/registrations?period=all',
            'details' => '/api/v1/ru/me/registrations/'.$this->seatId,
            'group' => '/api/v1/ru/me/registration-groups/'.$this->groupId,
        };
        $schema = match ($view) {
            'list' => 'MyRegistrationsResponse',
            'details' => 'MyRegistrationResponse',
            'group' => 'MyRegistrationGroupResponse',
        };
        $seatFrom = fn (array $body): array => match ($view) {
            'list' => $body['items'][0],
            'details' => $body['registration'],
            'group' => array_column($body['group']['seats'], null, 'registrationId')[$this->seatId] + ['event' => $body['group']['event']],
        };
        self::assertNotSame($this->db->fetchOne('SELECT pg_backend_pid()'), $this->clock->fetchOne('SELECT pg_backend_pid()'));
        $this->clock->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);
        if ($outerTransaction) {
            $this->clock->beginTransaction();
        }
        $committed = false;
        $this->clock->afterProjection = function () use (&$committed): void {
            // Проекция места уже прочитана. Независимый писатель действительно
            // фиксирует изменение события, отмену и финансовое намерение до
            // продолжения сборки DTO; отдельный наблюдатель видит этот commit.
            $this->db->beginTransaction();
            try {
                $this->db->executeStatement("UPDATE event_content SET starts_at = '2030-01-17 12:00:00+00', source_version = source_version + 1 WHERE source_id = ?", [$this->eventId]);
                self::getContainer()->get(CancelRegistration::class)->cancel(
                    new Participant($this->authorId, 'author-'.$this->email, ['ROLE_PARTICIPANT'], 'snapshot', ''), $this->seatId,
                );
                $this->db->commit();
            } finally {
                if ($this->db->isTransactionActive()) {
                    $this->db->rollBack();
                }
            }
            $observer = DriverManager::getConnection($this->db->getParams(), $this->db->getConfiguration());
            try {
                self::assertSame('cancelled', $observer->fetchOne('SELECT status FROM registration WHERE id = ?', [$this->seatId]));
                self::assertSame(1, (int) $observer->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]));
                self::assertSame(1, (int) $observer->fetchOne('SELECT count(*) FROM refund WHERE registration_id = ?', [$this->seatId]));
            } finally {
                $observer->close();
            }
            $committed = true;
        };

        try {
            $first = $seatFrom($this->request($path, $schema));
            self::assertTrue($committed, 'Отмена коммитится до завершения первого HTTP-ответа.');
            self::assertSame('confirmed', $first['status']);
            self::assertEquals(new \DateTimeImmutable('2030-01-16 12:00:00+00'), new \DateTimeImmutable($first['event']['startsAt']));
            self::assertNull($first['cancellation']);
            self::assertNull($first['financial']);
            self::assertNull($first['refund']);
            self::assertSame($paymentId, $first['payment'][0]['paymentId']);
            self::assertTrue($first['actions']['cancel']['allowed']);
            self::assertSame('full_refund', $first['actions']['cancel']['financialConsequence']['status']);

            $next = $seatFrom($this->request($path, $schema));
            self::assertSame('cancelled', $next['status']);
            self::assertEquals(new \DateTimeImmutable('2030-01-17 12:00:00+00'), new \DateTimeImmutable($next['event']['startsAt']));
            self::assertEquals(new \DateTimeImmutable($next['event']['startsAt']), new \DateTimeImmutable($next['cancellation']['startsAtAtCancellation']));
            self::assertSame('refund_pending', $next['financial']['status']);
            self::assertSame('reserved', $next['refund'][0]['status']);
            self::assertSame($paymentId, $next['refund'][0]['paymentId']);
            self::assertSame('cancelled', $next['actions']['cancel']['reason']);
            self::assertSame($outerTransaction ? 1 : 0, $this->clock->getTransactionNestingLevel(), 'GET не завершает и не меняет вложенность транзакции вызывающего.');
            self::assertSame('read committed', $this->clock->fetchOne('SHOW transaction_isolation'));
        } finally {
            if ($this->clock->isTransactionActive()) {
                $this->clock->rollBack();
            }
        }
    }

    public static function refundedExcessInstants(): iterable
    {
        yield 'до границы 24 часов' => ['2030-01-15 11:59:59.999999+00', 'full_refund', 100];
        yield 'после границы 24 часов' => ['2030-01-15 12:00:00.000001+00', 'no_refund', 0];
    }

    #[DataProvider('refundedExcessInstants')]
    public function testFullyRefundedExcessDoesNotHideTheAccountedConsequence(string $now, string $status, int $amount): void
    {
        $this->clock->now = $now;
        $this->paidSeat();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $capturedAt = new \DateTimeImmutable('2030-01-14 12:00:00+00');
        $primaryId = $this->seedAttempt('created');
        $primary = $manager->find(Payment::class, $primaryId);
        $primary->applySignedSuccess('primary-'.$primaryId, $capturedAt, $capturedAt, $capturedAt);
        $primary->markAccounted($capturedAt);
        $manager->flush();
        $excessId = $this->seedAttempt('created');
        $excess = $manager->find(Payment::class, $excessId);
        $excess->applySignedSuccess('excess-'.$excessId, $capturedAt, $capturedAt, $capturedAt);
        $excess->releaseOffer($capturedAt);
        $manager->flush();
        $intent = self::getContainer()->get(ReserveRefundIntent::class)->reserve(new RefundRequest(
            $excessId, RefundReason::ExcessPayment, null, 100,
        ));
        foreach ($this->allReads() as $seat) {
            self::assertSame('awaiting_reconciliation', $seat['actions']['cancel']['financialConsequence']['status'], 'Назначенный, но ещё не подтверждённый возврат не закрывает неопределённость.');
        }

        $this->db->beginTransaction();
        try {
            self::assertSame(RefundSettlement::Recorded, self::getContainer()->get(SettleRefund::class)->settle(
                $manager->find(Payment::class, $excessId), $manager->find(Refund::class, $intent->refund->getId()), 'refund-'.$excessId, $capturedAt,
            ));
            $manager->flush();
            $this->db->commit();
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }
        foreach ($this->allReads() as $seat) {
            $payments = array_column($seat['payment'], null, 'paymentId');
            self::assertSame('succeeded', $payments[$excessId]['status']);
            self::assertNull($payments[$excessId]['accountedAt']);
            self::assertSame('resolved_refunded', $payments[$excessId]['reviewStatus']);
            self::assertSame('succeeded', $seat['refund'][0]['status']);
            self::assertSame([
                'status' => $status, 'reason' => 'no_refund' === $status ? 'less_than_24_hours' : null,
                'amountMinor' => $amount, 'currency' => 'RUB',
            ], $seat['actions']['cancel']['financialConsequence']);
        }
    }

    #[DataProvider('operationStates')]
    public function testFreeUnpaidAndUnknownCapture(bool $paid, ?string $paymentStatus, bool $signed, string $status, ?string $reason, ?string $capture = null, ?string $review = null): void
    {
        if ($paid) {
            $this->paidSeat();
        }
        if (null !== $paymentStatus) {
            $id = $this->seedAttempt($paymentStatus, $capture);
            if (null !== $review) {
                $this->db->executeStatement('UPDATE payment SET review_status = ? WHERE id = ?', [$review, $id]);
            }
            if ($signed) {
                $this->db->executeStatement("INSERT INTO payment_webhook (id, payment_id, processing_status, event_type, gateway_event_id, gateway_payment_id, payload_hash, raw_body) VALUES (gen_random_uuid(), ?, 'received', 'payment.succeeded', ?, ?, ?, 'private-webhook')", [$id, 'event-'.$id, 'gateway-'.$id, str_repeat('a', 64)]);
            }
        }
        foreach ($this->allReads() as $seat) {
            $cancel = $seat['actions']['cancel'];
            self::assertTrue($cancel['allowed']);
            self::assertNull($cancel['reason']);
            self::assertSame(['status' => $status, 'reason' => $reason, 'amountMinor' => 'awaiting_reconciliation' === $status ? null : 0, 'currency' => $paid ? 'RUB' : null], $cancel['financialConsequence']);
        }
    }

    public static function blockedInstants(): iterable
    {
        yield 'за микросекунду до cutoff' => ['confirmed', '2030-01-16 11:44:59.999999+00', null, null];
        yield 'ровно cutoff включительно' => ['confirmed', '2030-01-16 11:45:00.000000+00', null, null];
        yield 'после cutoff на микросекунду' => ['confirmed', '2030-01-16 11:45:00.000001+00', null, 'cancellation_closed'];
        yield 'отменено' => ['cancelled', '2030-01-15 12:00:00+00', null, 'cancelled'];
        yield 'истекло' => ['expired', '2030-01-15 12:00:00+00', null, 'expired'];
        yield 'активный резерв за микросекунду до истечения' => ['pending_payment', '2030-01-15 11:59:59.999999+00', '2030-01-15 12:00:00+00', null];
        yield 'истечение резерва включительно' => ['pending_payment', '2030-01-15 12:00:00+00', '2030-01-15 12:00:00+00', 'expired'];
    }

    #[DataProvider('blockedInstants')]
    public function testAvailabilityAndDenialReason(string $stored, string $now, ?string $hold, ?string $reason): void
    {
        $this->clock->now = $now;
        $this->db->executeStatement("UPDATE registration SET status = ?, hold_created_at = ?, hold_expires_at = ? WHERE id = ?", [$stored, null === $hold ? null : '2030-01-15 11:30:00+00', $hold, $this->seatId]);
        foreach ($this->allReads() as $seat) {
            self::assertSame(null === $reason, $seat['actions']['cancel']['allowed']);
            self::assertSame($reason, $seat['actions']['cancel']['reason']);
            self::assertSame('2030-01-16T11:45:00.000000+00:00', $seat['actions']['cancel']['cutoffAt']);
            self::assertSame(null !== $reason, null === $seat['actions']['cancel']['financialConsequence']);
        }
    }

    public function testCommandRechecksTimeAndRightsAfterPermittedPreview(): void
    {
        $this->authenticate($this->email);
        self::assertTrue($this->request('/api/v1/ru/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration']['actions']['cancel']['allowed']);
        $this->db->executeStatement("UPDATE event_content SET starts_at = clock_timestamp() + interval '14 minutes' WHERE source_id = ?", [$this->eventId]);
        $this->client->request('POST', '/api/v1/registrations/'.$this->seatId.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 409, 'ErrorResponse');
        self::assertSame('cancellation_closed', json_decode($this->client->getResponse()->getContent(), true)['error']['code']);
        $this->db->executeStatement("UPDATE event_content SET starts_at = '2030-01-16 12:00:00+00' WHERE source_id = ?", [$this->eventId]);
        $this->db->executeStatement('UPDATE registration SET normalized_email = ? WHERE id = ?', ['changed-'.$this->email, $this->seatId]);
        $this->client->request('POST', '/api/v1/registrations/'.$this->seatId.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
        self::assertSame('confirmed', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$this->seatId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]));
    }

    private function paidSeat(): void
    {
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 100, price_currency = 'RUB' WHERE id = ?", [$this->seatId]);
    }

    private function seedAttempt(string $status, ?string $capture = null, bool $accounted = false, int $amount = 100): string
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        $id = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
        $payment = Payment::offer($id, $manager->find(RegistrationGroup::class, $this->groupId), 1,
            1 + (int) $this->db->fetchOne('SELECT COALESCE(max(attempt_number), 0) FROM payment WHERE group_id = ?', [$this->groupId]),
            new \DateTimeImmutable('2030-01-16 12:00:00+00'), 'RUB', 'private-key-'.$id, 'private-body', [
                ['id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'), 'registration' => $manager->find(Registration::class, $this->seatId), 'amountMinor' => $amount],
            ], new \DateTimeImmutable());
        $manager->persist($payment);
        $manager->flush();
        $this->db->executeStatement('UPDATE payment SET status = ?, captured_at = ?, accounted_at = ? WHERE id = ?', [$status, $capture, $accounted ? '2030-01-15 12:00:00+00' : null, $id]);
        $manager->clear();

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function allReads(): array
    {
        $before = $this->db->fetchAssociative('SELECT * FROM registration WHERE id = ?', [$this->seatId]);
        $refundsBefore = $this->db->fetchAllAssociative('SELECT f.id, f.status, f.amount_minor, f.updated_at FROM refund f JOIN payment p ON p.id = f.payment_id WHERE p.group_id = ? ORDER BY f.id', [$this->groupId]);
        $this->authenticate($this->email);
        $results = [];
        foreach (['ru', 'en'] as $locale) {
            $results[] = $this->request('/api/v1/'.$locale.'/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration'];
            $list = $this->request('/api/v1/'.$locale.'/me/registrations?period=all', 'MyRegistrationsResponse');
            self::assertSame(1, $list['pagination']['totalItems']);
            $results[] = $list['items'][0];
            $this->request('/api/v1/'.$locale.'/me/registration-groups/'.$this->groupId, 'ErrorResponse', 404);
            $this->request('/api/v1/'.$locale.'/me/registrations/'.$this->siblingId, 'ErrorResponse', 404);
        }
        $this->authenticate('author-'.$this->email);
        foreach (['ru', 'en'] as $locale) {
            $group = $this->request('/api/v1/'.$locale.'/me/registration-groups/'.$this->groupId, 'MyRegistrationGroupResponse')['group'];
            self::assertCount(2, $group['seats']);
            $results[] = array_column($group['seats'], null, 'registrationId')[$this->seatId];
        }
        self::assertSame($before, $this->db->fetchAssociative('SELECT * FROM registration WHERE id = ?', [$this->seatId]));
        self::assertSame($refundsBefore, $this->db->fetchAllAssociative('SELECT f.id, f.status, f.amount_minor, f.updated_at FROM refund f JOIN payment p ON p.id = f.payment_id WHERE p.group_id = ? ORDER BY f.id', [$this->groupId]));

        return $results;
    }

    private function authenticate(string $email): void
    {
        $id = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$id, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function request(string $path, string $schema, int $status = 200): array
    {
        $this->client->request('GET', $path);
        $response = $this->client->getResponse();
        $this->assertJsonResponse($response, $status, $schema);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        if (200 === $status && !str_contains($path, 'registration-groups')) {
            foreach (['private-'.$this->email, $this->siblingId, 'private-key', 'private-body', 'private-webhook', 'gateway-'] as $private) {
                self::assertStringNotContainsString($private, $response->getContent());
            }
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}

final class RegistrationActionsConnection extends Connection
{
    public string $now = '2030-01-15 12:00:00.000000+00';
    public ?\Closure $afterProjection = null;

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $row = parent::fetchAssociative($query, $params, $types);
        $this->afterProjection($query);

        return $row;
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);
        $this->afterProjection($query);

        return $rows;
    }

    private function afterProjection(string $sql): void
    {
        if (null !== $this->afterProjection && str_contains($sql, 'AS preview_at')) {
            $callback = $this->afterProjection;
            $this->afterProjection = null;
            $callback();
        }
    }

    public function getDatabasePlatform(): AbstractPlatform
    {
        return new TimestampPrecisionPlatform();
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?\Doctrine\DBAL\Cache\QueryCacheProfile $qcp = null): Result
    {
        if (str_contains($sql, 'AS preview_at')) {
            $sql = str_replace('clock_timestamp()', 'CAST('.$this->quote($this->now).' AS timestamptz)', $sql);
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }
}
