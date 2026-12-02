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
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Идемпотентность отмены с ключом и без него')]
final class CancellationIdempotencyTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $email;
    private string $seatId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'cancel-key-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
        $this->email = $this->eventId.'@example.org';
        $this->authorId = $this->seedUser('author-'.$this->email);
        $this->seatId = $this->seedSeat($this->eventId, $this->email, $this->authorId);
        $this->authenticate($this->email);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    public static function retryKeys(): iterable
    {
        yield 'без ключа' => [null, null];
        yield 'тот же ключ' => ['lost-response', 'lost-response'];
        yield 'разные ключи' => ['first', 'second'];
        yield 'ключ только на повторе' => [null, 'later'];
        yield 'ключ только на первой отмене' => ['first', null];
        yield 'пустой ключ' => ['', '   '];
    }

    #[DataProvider('retryKeys')]
    #[TestDox('Потерянный ответ повторяется после cutoff с неизменяемым снимком')]
    public function testRetryAfterCutoff(?string $firstKey, ?string $secondKey): void
    {
        $first = $this->cancel($this->seatId, $firstKey);
        $snapshot = $this->snapshot();
        $this->db->executeStatement("UPDATE event_content SET starts_at = now() - interval '1 minute', source_version = source_version + 1 WHERE source_id = ?", [$this->eventId]);

        self::assertSame($first, $this->cancel($this->seatId, $secondKey));
        self::assertSame($snapshot, $this->snapshot());
        $this->assertOneEffect();
    }

    #[TestDox('Участник и представитель с одинаковым ключом получают исходного исполнителя')]
    public function testDifferentAllowedCallersShareOneCancellationAndHaveIndependentKeys(): void
    {
        $first = $this->cancel($this->seatId, 'shared-key');
        $this->authenticate('author-'.$this->email);
        self::assertSame($first, $this->cancel($this->seatId, 'shared-key'));
        self::assertNotSame($this->authorId, $first['cancellation']['actorId']);
        $other = $this->seedSeat($this->eventId, 'other-'.$this->email, $this->authorId);
        $this->cancel($other, 'shared-key', 409);
        self::assertSame('idempotency_key_conflict', $this->body()['error']['code']);
        self::assertSame('confirmed', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$other]));
        $this->assertOneEffect();
        self::assertSame(2, (int) $this->db->fetchOne("SELECT count(*) FROM registration_request_key WHERE operation = 'cancelRegistration' AND group_id = ?", [$first['cancellation']['groupId']]));
    }

    #[TestDox('Одинаковый ключ создания и отмены независим, другой пользователь может использовать его для другого места')]
    public function testUserAndOperationScopes(): void
    {
        $this->authenticate('author-'.$this->email);
        $key = 'operation-key';
        $this->db->executeStatement(
            "INSERT INTO registration_request_key (id, owner_id, operation, idempotency_key, request_hash, group_id, response_snapshot)
             SELECT gen_random_uuid(), ?, 'createRegistrationGroup', ?, ?, group_id, '{}'::jsonb FROM registration WHERE id = ?",
            [$this->authorId, $key, str_repeat('0', 64), $this->seatId],
        );
        $this->cancel($this->seatId, $key);
        $other = $this->seedSeat($this->eventId, $this->email, $this->authorId);
        $this->authenticate($this->email);
        $this->cancel($other, $key);
        self::assertSame(3, (int) $this->db->fetchOne('SELECT count(*) FROM registration_request_key WHERE owner_id IN (SELECT id FROM identity_user WHERE normalized_email IN (?, ?))', [$this->email, 'author-'.$this->email]));
    }

    #[TestDox('Повтор с известным ключом не обходит действующую авторизацию и права')]
    public function testRetryStillRequiresCurrentAccess(): void
    {
        $this->cancel($this->seatId, 'private-key');
        $snapshot = $this->snapshot();
        $this->authenticate('stranger-'.$this->email);
        $this->cancel($this->seatId, 'private-key', 404);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->cancel($this->seatId, 'private-key', 401);
        self::assertSame($snapshot, $this->snapshot());
        $this->assertOneEffect();
    }

    #[TestDox('Слишком длинный ключ не отменяет место и не резервирует ключ')]
    public function testOversizedKeyIsRejectedWithoutEffects(): void
    {
        $this->cancel($this->seatId, str_repeat('я', 201), 422);
        self::assertSame('invalid_cancellation_request', $this->body()['error']['code']);
        self::assertFalse($this->snapshot());
        $this->cancel($this->seatId, str_repeat('я', 200));
        $this->assertOneEffect();
    }

    public static function concurrentRequests(): iterable
    {
        yield 'два допущенных пользователя одного места' => [false];
        yield 'один ключ пользователя для мест разных событий' => [true];
    }

    #[DataProvider('concurrentRequests')]
    #[TestDox('Конкурентные повторы сериализуют отмену и область ключа')]
    public function testConcurrentRequests(bool $differentEvents): void
    {
        $participantId = (string) $this->db->fetchOne('SELECT id FROM identity_user WHERE normalized_email = ?', [$this->email]);
        $otherEventId = $this->eventId.'-other';
        $otherSeatId = $this->seatId;
        if ($differentEvents) {
            $this->seedEvent($otherEventId);
            $otherSeatId = $this->seedSeat($otherEventId, $this->email, $this->authorId);
        }
        $this->db->commit();
        $processes = [];

        try {
            $this->db->beginTransaction();
            $this->db->executeQuery('SELECT source_id FROM event_content WHERE source_id IN (?, ?) ORDER BY source_id FOR UPDATE', [$this->eventId, $otherEventId])->fetchAllAssociative();
            $actors = [[$this->seatId, $participantId, $this->email], [
                $otherSeatId, $differentEvents ? $participantId : $this->authorId,
                $differentEvents ? $this->email : 'author-'.$this->email,
            ]];
            foreach ($actors as [$seatId, $userId, $email]) {
                $input = new InputStream();
                $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/cancellation-boundary.php', $seatId, $userId, $email, 'race-key'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1'], $input, 15);
                $processes[] = $process;
                $process->start();
                self::assertTrue($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY:')), $process->getErrorOutput());
                self::assertSame(1, preg_match('/READY:(\d+)/', $process->getOutput(), $matches));
                $input->write("GO\n");
                $input->close();
                $deadline = microtime(true) + 5;
                do {
                    $blocked = (int) $this->db->fetchOne('SELECT cardinality(pg_blocking_pids(CAST(? AS integer)))', [(int) $matches[1]]);
                    if (0 < $blocked || !$process->isRunning()) {
                        break;
                    }
                    usleep(1000);
                } while (microtime(true) < $deadline);
                self::assertGreaterThan(0, $blocked, 'Оба запроса должны реально ожидать общую блокировку события. '.$process->getOutput().$process->getErrorOutput());
            }
            $this->db->commit();
            $results = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                self::assertSame(1, preg_match('/RESULT:([^\n]+)/', $process->getOutput(), $matches));
                $results[] = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            }
            if ($differentEvents) {
                self::assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['accepted'])));
                $refused = array_values(array_filter($results, static fn (array $result): bool => !$result['accepted']))[0];
                self::assertSame(409, $refused['status']);
                self::assertSame('idempotency_key_conflict', $refused['reason']);
                self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id IN (?, ?)', [$this->seatId, $otherSeatId]));
            } else {
                self::assertTrue($results[0]['accepted']);
                self::assertSame($results[0], $results[1]);
                $this->assertOneEffect();
            }
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id IN (?, ?)', [$this->eventId, $otherEventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id IN (?, ?)', [$this->eventId, $otherEventId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE normalized_email IN (?, ?)', [$this->email, 'author-'.$this->email]);
        }
    }

    public static function lateRefundCases(): iterable
    {
        yield 'возврат доли' => [RefundReason::CancelledShare, 10000, 10000];
        yield 'полный возврат с большой долей' => [RefundReason::ExcessPayment, 9007199254740992, '9007199254740992'];
    }

    #[DataProvider('lateRefundCases')]
    #[TestDox('Позднее завершение возврата меняет финансовые состояния, сохраняя остальные факты повтора')]
    public function testLateRefundSettlementOnlyChangesFinancialPart(RefundReason $reason, int $shareAmount, int|string $wireAmount): void
    {
        $first = $this->cancel($this->seatId, 'refund-key');
        self::assertSame([], $first['refunds']);
        $snapshot = $this->snapshot();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?", [$shareAmount, $this->seatId]);
        $siblingId = $this->seedSeat($this->eventId, 'sibling-'.$this->email, $this->authorId, ['groupId' => $first['cancellation']['groupId']]);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 12345, price_currency = 'RUB' WHERE id = ?", [$siblingId]);
        $manager->clear();
        $paymentId = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
        $payment = Payment::offer(
            $paymentId, $manager->getReference(RegistrationGroup::class, $first['cancellation']['groupId']),
            1, 1, new \DateTimeImmutable('+10 minutes'), 'RUB', 'test-'.$paymentId, '{}',
            [
                ['id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'), 'registration' => $manager->getReference(Registration::class, $this->seatId), 'amountMinor' => $shareAmount],
                ['id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'), 'registration' => $manager->getReference(Registration::class, $siblingId), 'amountMinor' => 12345],
            ],
            new \DateTimeImmutable(),
        );
        $manager->persist($payment);
        $manager->flush();
        $this->db->executeStatement("UPDATE payment SET status = 'succeeded', captured_at = now() - interval '1 minute', gateway_payment_id = ? WHERE id = ?", ['gw-'.$paymentId, $paymentId]);
        $manager->clear();
        $fullRefund = RefundReason::ExcessPayment === $reason;
        $intent = self::getContainer()->get(ReserveRefundIntent::class)->reserve(new RefundRequest($paymentId, $reason, $fullRefund ? null : $this->seatId, $fullRefund ? $shareAmount + 12345 : $shareAmount));
        $pending = $this->cancel($this->seatId, 'refund-key');
        self::assertSame($first['cancellation'], $pending['cancellation']);
        self::assertCount(1, $pending['refunds']);
        self::assertSame('reserved', $pending['refunds'][0]['status']);
        self::assertSame($wireAmount, $pending['refunds'][0]['amountMinor'], 'Чужая доля не раскрывается даже при полном возврате платежа.');
        self::assertSame($wireAmount, $pending['financial']['payments'][0]['amountMinor']);
        self::assertCount(1, $pending['financial']['payments']);
        self::assertSame('not_required', $pending['financial']['payments'][0]['reviewStatus']);

        self::assertSame(RefundSettlement::Recorded, self::getContainer()->get(SettleRefund::class)->settle(
            $manager->find(Payment::class, $paymentId), $manager->find(Refund::class, $intent->refund->getId()), 'gw-refund-'.$paymentId, new \DateTimeImmutable(),
        ));
        $manager->flush();
        $settled = $this->cancel($this->seatId, 'refund-key');
        self::assertSame($pending['cancellation'], $settled['cancellation']);
        self::assertSame('succeeded', $settled['refunds'][0]['status']);
        self::assertSame('resolved_refunded', $settled['financial']['payments'][0]['reviewStatus']);
        $pending['refunds'][0]['status'] = 'succeeded';
        $pending['financial']['refunds'][0]['status'] = 'succeeded';
        $pending['financial']['status'] = 'refunded';
        $pending['financial']['payments'][0]['reviewStatus'] = 'resolved_refunded';
        self::assertSame($pending, $settled, 'Помимо подтверждения возврата и закрытия его сверки все факты Payment и снимок отмены неизменны.');
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
        $this->assertOneEffect();
    }

    private function authenticate(string $email): void
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, now() + interval '1 hour')", [$user, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function cancel(string $seatId, ?string $key = null, int $status = 200): array
    {
        $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation', server: null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $this->assertJsonResponse($this->client->getResponse(), $status, 200 === $status ? 'CancelRegistrationResponse' : 'ErrorResponse');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        return $this->body();
    }

    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function snapshot(): array|false
    {
        return $this->db->fetchAssociative('SELECT * FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]);
    }

    private function assertOneEffect(): void
    {
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$this->seatId]));
    }
}
