<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Payment\Entity\Payment;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
use App\Payment\ReserveRefundIntent;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\MailerInterface;

#[TestDox('Независимые состояния места и операций Payment в трёх личных GET')]
final class RegistrationStateProjectionTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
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
        $this->db->beginTransaction();
        $this->eventId = 'state-'.bin2hex(random_bytes(5));
        $this->email = $this->eventId.'@example.org';
        $this->seedEvent($this->eventId);
        $this->authorId = $this->seedUser('author-'.$this->email);
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->seatId = $this->seedSeat($this->eventId, $this->email, $this->authorId, ['groupId' => $this->groupId]);
        $this->siblingId = $this->seedSeat($this->eventId, 'private-'.$this->email, $this->authorId, ['groupId' => $this->groupId]);
        self::getContainer()->set('http_client', new MockHttpClient(static fn () => throw new \LogicException('GET не вызывает шлюз.')));
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        self::getContainer()->set('mailer', $mailer);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    public static function states(): iterable
    {
        yield 'бесплатное подтверждённое без операций' => ['confirmed', null, false, 0];
        yield 'бронь без попытки' => ['pending_payment', null, false, 100];
        yield 'попытка создана' => ['pending_payment', 'created', false, 100];
        yield 'неизвестный ответ' => ['pending_payment', 'uncertain', false, 100];
        yield 'оплата ожидается' => ['pending_payment', 'pending', false, 100];
        yield 'успех не подтверждает место сам по себе' => ['pending_payment', 'succeeded', false, 100];
        yield 'отказ не отменяет бронь' => ['pending_payment', 'failed', false, 100];
        yield 'истёкшая попытка не истекает место' => ['pending_payment', 'expired', false, 100];
        yield 'бронь истекла без worker, исход оплаты неизвестен' => ['pending_payment', 'uncertain', true, 100];
        yield 'подтверждённое платное и большая точная доля' => ['confirmed', 'succeeded', false, 9007199254740993];
    }

    #[DataProvider('states')]
    public function testSeatStateAndMoneyAreIndependent(string $storedStatus, ?string $paymentStatus, bool $expired, int $amount): void
    {
        $hold = 'pending_payment' === $storedStatus ? new \DateTimeImmutable($expired ? '-1 minute' : '+10 minutes') : null;
        $this->db->executeStatement(
            'UPDATE registration SET status = ?, price_amount_minor = ?, price_currency = ?, hold_created_at = ?, hold_expires_at = ? WHERE id = ?',
            [$storedStatus, $amount, 0 === $amount ? null : 'RUB', null === $hold ? null : (new \DateTimeImmutable('-20 minutes'))->format('c'), $hold?->format('c'), $this->seatId],
        );
        if (null !== $hold) {
            $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$hold->format('c'), $this->groupId]);
        }
        $paymentId = null === $paymentStatus ? null : $this->seedAttempt($paymentStatus, $amount);
        foreach ($this->allReads() as $seat) {
            self::assertSame($expired ? 'expired' : $storedStatus, $seat['status']);
            self::assertSame($hold?->format('c'), $seat['holdExpiresAt']);
            self::assertSame($amount > 9007199254740991 ? (string) $amount : $amount, $seat['amountMinor']);
            self::assertSame(0 === $amount ? null : 'RUB', $seat['currency']);
            self::assertNull($seat['cancellation']);
            self::assertNull($seat['financial']);
            self::assertNull($seat['refund']);
            if (null === $paymentId) {
                self::assertNull($seat['payment']);
            } else {
                self::assertCount(1, $seat['payment']);
                self::assertSame($paymentId, $seat['payment'][0]['paymentId']);
                self::assertSame($paymentStatus, $seat['payment'][0]['status']);
                self::assertSame($seat['amountMinor'], $seat['payment'][0]['amountMinor']);
            }
        }
    }

    public function testEveryAttemptAndReceivedSuccessRemainVisible(): void
    {
        $older = $this->seedAttempt('uncertain');
        $this->db->executeStatement('UPDATE payment SET offered = false WHERE id = ?', [$older]);
        $newer = $this->seedAttempt('failed');
        $this->db->executeStatement(
            "INSERT INTO payment_webhook (id, payment_id, processing_status, event_type, gateway_event_id, gateway_payment_id, payload_hash, raw_body)
             VALUES (gen_random_uuid(), ?, 'received', 'payment.succeeded', ?, ?, ?, 'webhook-secret')",
            [$newer, 'event-'.$newer, 'gateway-secret-'.$newer, str_repeat('a', 64)],
        );
        foreach ($this->allReads() as $seat) {
            self::assertSame([$older, $newer], array_column($seat['payment'], 'paymentId'));
            self::assertSame(['uncertain', 'failed'], array_column($seat['payment'], 'status'));
            self::assertNotNull($seat['payment'][1]['signedSuccessReceivedAt']);
            self::assertNull($seat['payment'][1]['accountedAt']);
        }
    }

    public static function refundStates(): iterable
    {
        foreach (['reserved', 'uncertain', 'succeeded', 'failed'] as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('refundStates')]
    public function testFullPaymentRefundShowsOnlyOwnShareWithoutCancellation(string $status): void
    {
        $amount = 9007199254740993;
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?", [$amount, $this->seatId]);
        $paymentId = $this->seedAttempt('succeeded', $amount, true);
        $refund = self::getContainer()->get(ReserveRefundIntent::class)->reserve(new RefundRequest(
            $paymentId, RefundReason::ExcessPayment, null, $amount + 73,
        ))->refund;
        $this->db->executeStatement('UPDATE refund SET status = ? WHERE id = ?', [$status, $refund->getId()]);
        foreach ($this->allReads() as $seat) {
            self::assertSame('confirmed', $seat['status']);
            self::assertNull($seat['cancellation']);
            self::assertNull($seat['financial']);
            self::assertSame('2030-01-01T10:00:00.250000+00:00', $seat['payment'][0]['capturedAt']);
            self::assertSame('open', $seat['payment'][0]['reviewStatus']);
            self::assertCount(1, $seat['refund']);
            self::assertSame($status, $seat['refund'][0]['status']);
            self::assertSame((string) $amount, $seat['refund'][0]['amountMinor']);
        }
    }

    private function seedAttempt(string $status, int $amount = 100, bool $captured = false): string
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        $id = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
        $payment = Payment::offer(
            $id, $manager->find(RegistrationGroup::class, $this->groupId), 1,
            1 + (int) $this->db->fetchOne('SELECT COALESCE(max(attempt_number), 0) FROM payment WHERE group_id = ?', [$this->groupId]),
            new \DateTimeImmutable('+10 minutes'), 'RUB', 'idempotency-secret-'.$id, '{"private":"request-secret"}',
            array_map(fn (string $seatId): array => [
                'id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
                'registration' => $manager->find(Registration::class, $seatId),
                'amountMinor' => $seatId === $this->seatId ? $amount : 73,
            ], [$this->seatId, $this->siblingId]), new \DateTimeImmutable(),
        );
        if ($captured) {
            $payment->applySignedSuccess('gateway-secret-'.$id, new \DateTimeImmutable('2030-01-01T10:00:00.250000+00:00'), new \DateTimeImmutable(), new \DateTimeImmutable());
            $payment->openReview('review-secret', new \DateTimeImmutable());
        }
        $manager->persist($payment);
        $manager->flush();
        $this->db->executeStatement('UPDATE payment SET status = ? WHERE id = ?', [$status, $id]);
        $manager->clear();

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function allReads(): array
    {
        $before = $this->snapshot();
        $results = [];
        $this->authenticate($this->email);
        foreach (['ru', 'en'] as $locale) {
            $results[] = $this->request('/api/v1/'.$locale.'/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration'];
            $list = $this->request('/api/v1/'.$locale.'/me/registrations', 'MyRegistrationsResponse');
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
        $this->authenticate('stranger-'.$this->email);
        $this->request('/api/v1/ru/me/registrations/'.$this->seatId, 'ErrorResponse', 404);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->request('/api/v1/ru/me/registrations/'.$this->seatId, 'ErrorResponse', 401);
        self::assertSame($before, $this->snapshot());

        return $results;
    }

    private function authenticate(string $email): void
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, now() + interval '1 hour')", [$user, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function request(string $path, string $schema, int $status = 200): array
    {
        $this->client->request('GET', $path);
        $response = $this->client->getResponse();
        $this->assertJsonResponse($response, $status, $schema);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        if (200 === $status && !str_contains($path, 'registration-groups')) {
            foreach (['private-'.$this->email, $this->siblingId, 'gateway-secret', 'request-secret', 'idempotency-secret', 'webhook-secret', 'review-secret', 'redirectUrl'] as $secret) {
                self::assertStringNotContainsString($secret, (string) $response->getContent());
            }
        }

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function snapshot(): array
    {
        return [
            $this->db->fetchAllAssociative('SELECT * FROM registration WHERE group_id = ? ORDER BY id', [$this->groupId]),
            $this->db->fetchAllAssociative('SELECT * FROM registration_group WHERE id = ?', [$this->groupId]),
            $this->db->fetchAllAssociative("SELECT p.*, encode(p.request_body, 'hex') AS request_body FROM payment p WHERE group_id = ? ORDER BY id", [$this->groupId]),
            $this->db->fetchAllAssociative("SELECT f.*, encode(f.request_body, 'hex') AS request_body FROM refund f JOIN payment p ON p.id = f.payment_id WHERE p.group_id = ? ORDER BY f.id", [$this->groupId]),
        ];
    }
}
