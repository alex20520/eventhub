<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Payment\Entity\Payment;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
use App\Payment\ReserveRefundIntent;
use App\Registration\CreateRegistration;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;

#[TestDox('Атомарная отмена части оплачиваемой группы')]
final class PartialCancellationTest extends WebTestCase
{
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $eventId;
    private string $groupId;
    private string $paymentId;
    /** @var list<string> */
    private array $seatIds;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        self::getContainer()->set('http_client', new MockHttpClient(static function (): never {
            throw new \LogicException('Отмена, чтение и отказ оплаты не должны вызывать шлюз.');
        }));
        $this->eventId = 'partial-cancel-'.bin2hex(random_bytes(5));
        $email = $this->eventId.'@example.org';
        $authorId = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, now() + interval '1 hour')", [$authorId, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
        $this->seedEvent($this->eventId, ['priceAmountMinor' => 100, 'priceCurrency' => 'RUB']);
        $group = self::getContainer()->get(CreateRegistration::class)->create($authorId, $email, $this->eventId, [
            new SeatParticipant('Первый', 'first-'.$email),
            new SeatParticipant('Второй', 'second-'.$email),
        ], null);
        $this->groupId = $group->groupId;
        $this->seatIds = array_column($group->seats, 'registrationId');
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->paymentId = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
        $payment = Payment::offer(
            $this->paymentId, $manager->find(RegistrationGroup::class, $this->groupId),
            1, 1, $group->holdExpiresAt, 'RUB', 'test-'.$this->paymentId, '{}',
            array_map(fn (string $seatId): array => [
                'id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
                'registration' => $manager->find(Registration::class, $seatId), 'amountMinor' => 100,
            ], $this->seatIds),
            new \DateTimeImmutable(),
        );
        $payment->recordGatewayPending('gw-'.$this->paymentId, 'https://gateway.test/old-offer', new \DateTimeImmutable());
        $manager->persist($payment);
        $manager->flush();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Отмена одного из двух мест по 100 сохраняет 100 и срок, последнего — исключает оплату')]
    public function testCompositionAndOffersFollowRealCancellation(): void
    {
        $before = $this->db->fetchAllAssociative('SELECT * FROM registration WHERE group_id = ? ORDER BY id', [$this->groupId]);
        $deadline = $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]);
        $this->client->request('GET', '/api/v1/registration-groups/'.$this->groupId.'/payment-status');
        self::assertSame('https://gateway.test/old-offer', $this->body()['offer']['redirectUrl']);
        // Текущая цена события не должна менять сохранённые цены мест.
        $this->db->executeStatement('UPDATE event_content SET price_amount_minor = 999 WHERE source_id = ?', [$this->eventId]);

        $this->cancel($this->seatIds[0]);
        $this->client->request('GET', '/api/v1/registration-groups/'.$this->groupId.'/payment-status');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $status = $this->body();
        self::assertSame(100, $status['amountMinor']);
        self::assertSame(2, $status['paymentVersion']);
        self::assertNull($status['offer']);
        self::assertFalse($this->db->fetchOne('SELECT offered FROM payment WHERE id = ?', [$this->paymentId]));
        self::assertSame($deadline, $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]));
        $siblingBefore = array_values(array_filter($before, fn (array $row): bool => $row['id'] === $this->seatIds[1]))[0];
        self::assertSame($siblingBefore, $this->db->fetchAssociative('SELECT * FROM registration WHERE id = ?', [$this->seatIds[1]]));
        self::assertSame(200, (int) $this->db->fetchOne('SELECT amount_minor FROM payment WHERE id = ?', [$this->paymentId]));

        $this->cancel($this->seatIds[0]);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]));
        $this->cancel($this->seatIds[1]);
        $this->client->request('GET', '/api/v1/registration-groups/'.$this->groupId.'/payment-status');
        self::assertSame(0, $this->body()['amountMinor']);
        self::assertSame(3, $this->body()['paymentVersion']);
        self::assertNull($this->body()['offer']);
        $this->client->jsonRequest('POST', '/api/v1/registration-groups/'.$this->groupId.'/payments', ['paymentVersion' => 3]);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('no_pending_seats', $this->body()['error']['details']['reason']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]));
        self::assertSame($deadline, $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]));
    }

    #[TestDox('Сбой перед commit откатывает отмену, историю, ключ, версию, предложение и финансовое задание')]
    public function testFailureBeforeCommitRollsBackEveryEffect(): void
    {
        $this->db->executeStatement("UPDATE payment SET status = 'succeeded', captured_at = now() - interval '1 minute' WHERE id = ?", [$this->paymentId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $before = $this->databaseState();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $db = $this->db;
        $groupId = $this->groupId;
        // Сбой моделируется после сохранения настоящего намерения Payment
        // в транзакции отмены; его автоматическое назначение относится к 3.3.
        $refunds = self::getContainer()->get(ReserveRefundIntent::class);
        $request = new RefundRequest($this->paymentId, RefundReason::CancelledShare, $this->seatIds[0], 100);
        $storeIntent = static fn () => $refunds->reserve($request);
        $listener = new class($db, $groupId, $storeIntent) {
            public bool $sawWrites = false;

            public function __construct(private Connection $db, private string $groupId, private \Closure $storeIntent)
            {
            }

            public function postFlush(): void
            {
                if ($this->sawWrites) {
                    return;
                }
                self::assertFlushed($this->db, $this->groupId);
                $this->sawWrites = true;
                ($this->storeIntent)();
                \PHPUnit\Framework\Assert::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]));
                throw new \RuntimeException('test_failure_before_commit');
            }

            private static function assertFlushed(Connection $db, string $groupId): void
            {
                \PHPUnit\Framework\Assert::assertSame(2, (int) $db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$groupId]));
                \PHPUnit\Framework\Assert::assertSame(1, (int) $db->fetchOne("SELECT count(*) FROM registration WHERE group_id = ? AND status = 'cancelled'", [$groupId]));
                \PHPUnit\Framework\Assert::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));
            }
        };
        $manager->getEventManager()->addEventListener([Events::postFlush], $listener);
        $this->client->catchExceptions(false);
        try {
            $this->client->request('POST', '/api/v1/registrations/'.$this->seatIds[0].'/cancellation', server: ['HTTP_IDEMPOTENCY_KEY' => 'rollback-key']);
            self::fail('Ожидался сбой перед commit.');
        } catch (\RuntimeException $error) {
            self::assertSame('test_failure_before_commit', $error->getMessage());
            self::assertTrue($listener->sawWrites);
        } finally {
            $manager->getEventManager()->removeEventListener([Events::postFlush], $listener);
        }
        self::assertSame($before, $this->databaseState());
        $this->cancel($this->seatIds[0]);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]));
    }

    private function databaseState(): array
    {
        $state = [];
        foreach (['registration_group', 'registration', 'payment', 'registration_request_key'] as $table) {
            $state[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' WHERE '.('registration_group' === $table ? 'id' : 'group_id').' = ? ORDER BY id', [$this->groupId]);
        }
        foreach (['registration_history', 'registration_cancellation'] as $table) {
            $order = 'registration_cancellation' === $table ? 'cancellation_id' : 'id';
            $state[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' WHERE registration_id IN (SELECT id FROM registration WHERE group_id = ?) ORDER BY '.$order, [$this->groupId]);
        }
        $state['refund'] = $this->db->fetchAllAssociative('SELECT * FROM refund WHERE payment_id = ? ORDER BY id', [$this->paymentId]);
        foreach ($state as &$rows) {
            foreach ($rows as &$row) {
                foreach ($row as &$value) {
                    if (is_resource($value)) {
                        $value = stream_get_contents($value);
                    }
                }
                unset($value);
            }
            unset($row);
        }
        unset($rows);

        return $state;
    }

    private function cancel(string $seatId): void
    {
        $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation');
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
