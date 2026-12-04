<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
use App\Payment\RefundSettlement;
use App\Payment\ReserveRefundIntent;
use App\Payment\SettleRefund;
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

#[TestDox('Актуальные финансовые факты отмены в HTTP API')]
final class CancellationFinancialStateApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $email;
    private string $seatId;
    private string $siblingId;
    private string $groupId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'financial-api-'.bin2hex(random_bytes(5));
        $this->email = $this->eventId.'@example.org';
        $this->seedEvent($this->eventId);
        $this->authorId = $this->seedUser('author-'.$this->email);
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->seatId = $this->seedSeat($this->eventId, $this->email, $this->authorId, ['groupId' => $this->groupId]);
        $this->siblingId = $this->seedSeat($this->eventId, 'private-'.$this->email, $this->authorId, ['groupId' => $this->groupId]);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 100, price_currency = 'RUB' WHERE group_id = ?", [$this->groupId]);
        $this->authenticate($this->email);
        self::getContainer()->set('http_client', new MockHttpClient(static fn () => throw new \LogicException('Чтение и отмена не вызывают шлюз.')));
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

    public static function attemptCases(): iterable
    {
        yield 'нет операции' => [null, 'not_required', 'unpaid'];
        yield 'создана, результат не установлен' => ['created', 'awaiting_reconciliation', null];
        yield 'неизвестный исход' => ['uncertain', 'awaiting_reconciliation', null];
        yield 'ожидающая попытка не доказывает отсутствие списания' => ['pending', 'awaiting_reconciliation', null];
        yield 'окончательный отказ' => ['failed', 'not_required', 'unpaid'];
        yield 'подтверждённое истечение' => ['expired', 'not_required', 'unpaid'];
        yield 'списание ещё не применено' => ['succeeded', 'awaiting_reconciliation', null];
    }

    #[DataProvider('attemptCases')]
    public function testAbsentAttemptAndUnknownOutcomeAreDifferent(?string $paymentStatus, string $status, ?string $reason): void
    {
        $paymentId = null === $paymentStatus ? null : $this->seedAttempt($paymentStatus);
        $result = $this->cancel();
        self::assertSame($status, $result['financial']['status']);
        self::assertSame($reason, $result['financial']['reason']);
        self::assertSame([], $result['financial']['refunds']);
        self::assertCount(null === $paymentId ? 0 : 1, $result['financial']['payments']);
        if (null !== $paymentId) {
            self::assertSame($paymentStatus, $result['financial']['payments'][0]['status']);
            self::assertSame(100, $result['financial']['payments'][0]['amountMinor']);
        }
        $this->assertAllReads($result);
    }

    #[DataProvider('managementMoneyCases')]
    public function testAdminListUsesCurrentPaymentAndCancellationFacts(string $attempt, string $expected): void
    {
        $this->seedAttempt($attempt, 'succeeded' === $attempt);
        $this->cancel();
        $admin = 'admin-'.$this->email;
        $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $this->seedUser($admin)]);
        $this->authenticate($admin);
        $this->client->request('GET', '/api/v1/admin/events/'.$this->eventId.'/participants?status=all');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'ManagementParticipants');
        $rows = array_column(json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'], null, 'registrationId');
        self::assertSame($expected, $rows[$this->seatId]['financial']['status']);
        self::assertSame('cancelled', $rows[$this->seatId]['status']);
        self::assertSame($attempt, $rows[$this->seatId]['payment'][0]['status']);
        self::assertFalse($rows[$this->seatId]['actions']['cancel']['allowed']);
        self::assertTrue($rows[$this->siblingId]['actions']['cancel']['allowed']);
        $history = $this->request('GET', '/api/v1/admin/registrations/'.$this->seatId.'/history', 'RegistrationHistoryPage');
        $facts = array_values(array_filter($history['timeline'], static fn ($fact) => 'payment' === $fact['kind']));
        self::assertEqualsCanonicalizing(['created', $attempt], array_column($facts, 'toStatus'));
        $operation = array_column($facts, null, 'toStatus')[$attempt];
        self::assertSame('100', $operation['amountMinor']);
        self::assertNull($operation['actorId']);
        $this->db->executeStatement('UPDATE payment SET status = status WHERE id = ?', [$operation['operationId']]);
        $again = $this->request('GET', '/api/v1/admin/registrations/'.$this->seatId.'/history', 'RegistrationHistoryPage');
        self::assertSame($history['timeline'], $again['timeline']);
        if ('succeeded' === $attempt) {
            self::assertNotNull($operation['capturedAt']);
            self::assertNotNull($operation['receivedAt']);
            self::assertNotSame($operation['capturedAt'], $operation['receivedAt']);
            self::assertContains('reserved', array_column($history['timeline'], 'toStatus'));
        }
    }

    public function testHistoryDatesRefundFromAppliedNotification(): void
    {
        $payment = $this->seedAttempt('succeeded', true);
        $this->cancel();
        $external = 'refund-'.$payment;
        $this->db->executeStatement(
            "UPDATE refund SET status = 'succeeded', gateway_refund_id = ? WHERE payment_id = ? AND registration_id = ?",
            [$external, $payment, $this->seatId],
        );
        foreach (['refund_document_conflict_amount' => '10:00', 'refund_succeeded_applied' => '11:00'] as $result => $time) {
            $this->db->executeStatement(
                "INSERT INTO payment_webhook (id, payment_id, processing_status, result, event_type, gateway_event_id,
                    gateway_payment_id, gateway_refund_id, payload_hash, raw_body, received_at)
                 VALUES (gen_random_uuid(), ?, 'processed', ?, 'refund.succeeded', ?, ?, ?, ?, 'private', ?)",
                [$payment, $result, bin2hex(random_bytes(12)), 'gateway-secret-'.$payment, $external,
                    str_repeat('a', 64), '2026-01-02 '.$time.':00+00'],
            );
        }
        $email = 'admin-'.$this->email;
        $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $this->seedUser($email)]);
        $this->authenticate($email);
        $history = $this->request('GET', '/api/v1/admin/registrations/'.$this->seatId.'/history', 'RegistrationHistoryPage');
        $refunds = array_filter($history['timeline'], static fn ($fact) => 'refund' === $fact['kind'] && 'succeeded' === $fact['toStatus']);
        self::assertCount(1, $refunds);
        self::assertEquals(new \DateTimeImmutable('2026-01-02 11:00:00+00'), new \DateTimeImmutable(reset($refunds)['receivedAt']));
    }

    public static function managementMoneyCases(): iterable
    {
        yield ['uncertain', 'awaiting_reconciliation'];
        yield ['succeeded', 'refund_pending'];
    }

    public function testFreeSeatHasExplicitReason(): void
    {
        $this->db->executeStatement('UPDATE registration SET price_amount_minor = 0, price_currency = NULL WHERE id = ?', [$this->seatId]);
        $result = $this->cancel();
        self::assertSame('not_required', $result['financial']['status']);
        self::assertSame('free_seat', $result['financial']['reason']);
        $this->assertAllReads($result);
    }

    public function testZeroShareDoesNotWaitForPaymentOfOtherSeats(): void
    {
        $this->db->executeStatement('UPDATE registration SET price_amount_minor = 0, price_currency = NULL WHERE id = ?', [$this->seatId]);
        $this->seedAttempt('pending', ownShare: 0);
        $result = $this->cancel();
        self::assertSame('not_required', $result['financial']['status']);
        self::assertSame('free_seat', $result['financial']['reason']);
        self::assertSame(0, $result['financial']['payments'][0]['amountMinor']);
        $this->assertAllReads($result);
    }

    public function testCancellationInstantStaysUtcWithDifferentDatabaseTimezone(): void
    {
        $this->db->executeStatement("SET LOCAL TIME ZONE 'Asia/Tokyo'");
        $result = $this->cancel();
        self::assertStringEndsWith('+00:00', $result['cancellation']['cancelledAt']);
        $this->assertAllReads($result);
    }

    public function testReconciliationThenNoRefundUsesOriginalSnapshotAfterReschedule(): void
    {
        $paymentId = $this->seedAttempt('uncertain');
        $this->db->executeStatement("UPDATE event_content SET starts_at = now() + interval '12 hours' WHERE source_id = ?", [$this->eventId]);
        $first = $this->cancel();
        self::assertSame('awaiting_reconciliation', $first['financial']['status']);
        $snapshot = $this->snapshot();
        $captured = (new \DateTimeImmutable($first['cancellation']['cancelledAt']))->modify('-1 minute');
        $this->db->executeStatement("UPDATE payment SET status = 'succeeded', captured_at = ?, accounted_at = now(), gateway_payment_id = ? WHERE id = ?", [$captured->format('Y-m-d H:i:s.uP'), 'gateway-secret-'.$paymentId, $paymentId]);
        $this->db->executeStatement("UPDATE event_content SET starts_at = now() + interval '90 days' WHERE source_id = ?", [$this->eventId]);
        $result = $this->cancel();
        self::assertSame('no_refund', $result['financial']['status']);
        self::assertSame('less_than_24_hours', $result['financial']['reason']);
        self::assertSame($first['cancellation'], $result['cancellation']);
        self::assertSame($snapshot, $this->snapshot());
        $this->assertAllReads($result);
    }

    public function testRefundProgressChangesOnlyFinancialFactsAndPreservesCurrentAccess(): void
    {
        $paymentId = $this->seedAttempt('succeeded', true);
        $first = $this->cancel();
        self::assertSame('refund_pending', $first['financial']['status']);
        self::assertSame('reserved', $first['refunds'][0]['status']);
        $snapshot = $this->snapshot();
        $refundId = $first['refunds'][0]['refundId'];
        $this->db->executeStatement("UPDATE refund SET status = 'uncertain' WHERE id = ?", [$refundId]);
        $unknown = $this->cancel();
        self::assertSame('refund_pending', $unknown['financial']['status']);
        self::assertSame('uncertain', $unknown['refunds'][0]['status']);
        $this->assertAllReads($unknown);

        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        self::assertSame(RefundSettlement::Recorded, self::getContainer()->get(SettleRefund::class)->settle(
            $manager->find(Payment::class, $paymentId), $manager->find(Refund::class, $refundId), 'external-refund-secret', new \DateTimeImmutable(),
        ));
        $manager->flush();
        $this->db->executeStatement("UPDATE event_content SET starts_at = now() - interval '1 minute' WHERE source_id = ?", [$this->eventId]);
        $result = $this->cancel();
        self::assertSame('refunded', $result['financial']['status']);
        self::assertSame($first['cancellation'], $result['cancellation']);
        self::assertSame($snapshot, $this->snapshot());
        $this->assertAllReads($result, 'past');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$this->seatId]));

        $this->authenticate('stranger-'.$this->email);
        $this->request('GET', '/api/v1/ru/me/registrations/'.$this->seatId, 'ErrorResponse', 404);
        $this->request('POST', '/api/v1/registrations/'.$this->seatId.'/cancellation', 'ErrorResponse', 404);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->request('POST', '/api/v1/registrations/'.$this->seatId.'/cancellation', 'ErrorResponse', 401);
    }

    public function testFailedRefundDoesNotClaimNoEntitlementOrCompletion(): void
    {
        $this->seedAttempt('succeeded', true);
        $first = $this->cancel();
        $this->db->executeStatement("UPDATE refund SET status = 'failed' WHERE id = ?", [$first['refunds'][0]['refundId']]);
        $result = $this->cancel();
        self::assertSame('refund_failed', $result['financial']['status']);
        self::assertNull($result['financial']['reason']);
        self::assertSame('failed', $result['refunds'][0]['status']);
        $this->assertAllReads($result);
    }

    public function testReceivedSignedSuccessIsNotHiddenByTerminalAttempt(): void
    {
        $paymentId = $this->seedAttempt('failed');
        $this->db->executeStatement(
            "INSERT INTO payment_webhook (id, payment_id, processing_status, event_type, gateway_event_id, gateway_payment_id, payload_hash, raw_body)
             VALUES (gen_random_uuid(), ?, 'received', 'payment.succeeded', ?, ?, ?, ?)",
            [$paymentId, 'event-'.$paymentId, 'gateway-secret-'.$paymentId, str_repeat('a', 64), 'webhook-secret'],
        );
        $result = $this->cancel();
        self::assertSame('awaiting_reconciliation', $result['financial']['status']);
        self::assertNull($result['financial']['reason']);
        self::assertSame('failed', $result['financial']['payments'][0]['status']);
        $this->assertAllReads($result);
    }

    public function testPartialRefundIsNotPresentedAsCompletedFullShare(): void
    {
        $this->seedAttempt('succeeded', true);
        $first = $this->cancel();
        $this->db->executeStatement("UPDATE refund SET amount_minor = 40, status = 'succeeded' WHERE id = ?", [$first['refunds'][0]['refundId']]);
        $result = $this->cancel();
        self::assertSame('awaiting_reconciliation', $result['financial']['status']);
        self::assertSame(40, $result['financial']['refunds'][0]['amountMinor']);
        $this->assertAllReads($result);
    }

    public static function excessRefundCases(): iterable
    {
        foreach ([false, true] as $accounted) {
            foreach (['reserved' => 'refund_pending', 'uncertain' => 'refund_pending', 'failed' => 'refund_failed', 'succeeded' => 'refunded'] as $refundStatus => $status) {
                $noRefund = $accounted && 'succeeded' === $refundStatus;
                yield ($accounted ? 'учтённая доля без возврата' : 'без учтённого платежа').' / '.$refundStatus => [
                    $accounted, $refundStatus, $noRefund ? 'no_refund' : $status,
                    $noRefund ? 'less_than_24_hours' : null,
                ];
            }
        }
    }

    #[DataProvider('excessRefundCases')]
    public function testExcessRefundDoesNotReplaceAccountedShareDecision(bool $accounted, string $refundStatus, string $status, ?string $reason): void
    {
        $this->db->executeStatement("UPDATE event_content SET starts_at = now() + interval '12 hours' WHERE source_id = ?", [$this->eventId]);
        if ($accounted) {
            $this->seedAttempt('succeeded', true);
        }
        $first = $this->cancel();
        $snapshot = $this->snapshot();
        $paymentId = $this->seedAttempt('succeeded');
        $this->db->executeStatement("UPDATE payment SET captured_at = now() - interval '1 minute', gateway_payment_id = ? WHERE id = ?", ['gateway-secret-'.$paymentId, $paymentId]);
        $refund = self::getContainer()->get(ReserveRefundIntent::class)->reserve(new RefundRequest(
            $paymentId, RefundReason::ExcessPayment, null, 200,
        ))->refund;
        $this->db->executeStatement('UPDATE refund SET status = ? WHERE id = ?', [$refundStatus, $refund->getId()]);

        $result = $this->cancel();
        self::assertSame($status, $result['financial']['status']);
        self::assertSame($reason, $result['financial']['reason']);
        self::assertSame($first['cancellation'], $result['cancellation']);
        self::assertSame($snapshot, $this->snapshot());
        self::assertCount($accounted ? 2 : 1, $result['financial']['payments']);
        self::assertCount(1, $result['financial']['refunds']);
        self::assertSame($paymentId, $result['financial']['refunds'][0]['paymentId']);
        self::assertSame('excess_payment', $result['financial']['refunds'][0]['reason']);
        self::assertSame($refundStatus, $result['financial']['refunds'][0]['status']);
        self::assertSame(100, $result['financial']['refunds'][0]['amountMinor']);
        $this->assertAllReads($result);
    }

    private function seedAttempt(string $status, bool $accounted = false, int $ownShare = 100): string
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $id = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
        $payment = Payment::offer(
            $id, $manager->find(RegistrationGroup::class, $this->groupId),
            (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]),
            1 + (int) $this->db->fetchOne('SELECT COALESCE(max(attempt_number), 0) FROM payment WHERE group_id = ?', [$this->groupId]),
            new \DateTimeImmutable('+10 minutes'), 'RUB', 'idempotency-secret-'.$id, '{"private":"request-secret"}',
            array_map(fn (string $seatId): array => [
                'id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
                'registration' => $manager->find(Registration::class, $seatId), 'amountMinor' => $seatId === $this->seatId ? $ownShare : 100,
            ], [$this->seatId, $this->siblingId]), new \DateTimeImmutable(),
        );
        if ($accounted) {
            $payment->applySignedSuccess('gateway-secret-'.$id, new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable(), new \DateTimeImmutable());
            $payment->markAccounted(new \DateTimeImmutable());
        }
        $manager->persist($payment);
        $manager->flush();
        if (!$accounted) {
            $this->db->executeStatement('UPDATE payment SET status = ? WHERE id = ?', [$status, $id]);
            $manager->clear();
        }

        return $id;
    }

    private function assertAllReads(array $result, string $period = 'current'): void
    {
        foreach (['ru', 'en'] as $locale) {
            $detail = $this->request('GET', '/api/v1/'.$locale.'/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration'];
            $list = $this->request('GET', '/api/v1/'.$locale.'/me/registrations?period='.$period, 'MyRegistrationsResponse');
            self::assertSame(1, $list['pagination']['totalItems']);
            foreach ([$detail, $list['items'][0]] as $seat) {
                self::assertSame('cancelled', $seat['status']);
                self::assertSame($result['cancellation'], $seat['cancellation']);
                self::assertSame($result['financial'], $seat['financial']);
                self::assertSame($result['financial']['payments'] ?: null, $seat['payment']);
                self::assertSame($result['financial']['refunds'] ?: null, $seat['refund']);
            }
        }
        $this->request('GET', '/api/v1/ru/me/registration-groups/'.$this->groupId, 'ErrorResponse', 404);
        $this->authenticate('author-'.$this->email);
        $group = $this->request('GET', '/api/v1/ru/me/registration-groups/'.$this->groupId, 'MyRegistrationGroupResponse')['group'];
        self::assertCount(2, $group['seats']);
        $seat = array_column($group['seats'], null, 'registrationId')[$this->seatId];
        self::assertSame($result['financial'], $seat['financial']);
        self::assertSame($result['financial']['payments'] ?: null, $seat['payment']);
        self::assertSame($result['financial']['refunds'] ?: null, $seat['refund']);
        self::assertSame($result['cancellation'], $seat['cancellation']);
        $this->authenticate($this->email);
    }

    private function authenticate(string $email): void
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, now() + interval '1 hour')", [$user, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function cancel(): array
    {
        return $this->request('POST', '/api/v1/registrations/'.$this->seatId.'/cancellation', 'CancelRegistrationResponse');
    }

    private function request(string $method, string $path, string $schema, int $status = 200): array
    {
        $this->client->request($method, $path, server: ['HTTP_IDEMPOTENCY_KEY' => 'financial-retry']);
        $response = $this->client->getResponse();
        $this->assertJsonResponse($response, $status, $schema);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        if (200 === $status && !str_contains($path, 'registration-groups')) {
            foreach (['private-'.$this->email, $this->siblingId, 'gateway-secret', 'request-secret', 'idempotency-secret', 'external-refund-secret', 'redirectUrl', 'review_reason'] as $private) {
                self::assertStringNotContainsString($private, (string) $response->getContent());
            }
        }

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function snapshot(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]);
    }
}
