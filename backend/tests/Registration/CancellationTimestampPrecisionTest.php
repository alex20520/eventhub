<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Doctrine\Platform\TimestampPrecisionPlatform;
use App\Identity\Participant;
use App\Payment\ChangeGroupPaymentComposition;
use App\Payment\PlanCancellationPayment;
use App\Payment\Repository\PaymentRepository;
use App\Payment\Repository\RefundRepository;
use App\Payment\ReserveRefundIntent;
use App\Registration\CancelRegistration;
use App\Registration\DTO\Output\RegistrationCancellationOutputDTO;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationCancellation;
use App\Registration\RegistrationAccess;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Один точный момент отмены проходит команду, ORM и HTTP-повтор')]
final class CancellationTimestampPrecisionTest extends WebTestCase
{
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $eventId;
    private Participant $actor;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $suffix = bin2hex(random_bytes(6));
        $this->eventId = 'cancellation-precision-'.$suffix;
        $email = 'cancellation-precision-'.$suffix.'@example.org';
        $this->actor = new Participant($this->seedUser($email), $email, ['ROLE_PARTICIPANT'], 'precision', '');
        $this->token = bin2hex(random_bytes(32));
        $this->db->executeStatement(
            "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$this->actor->id, hash('sha256', $this->token)],
        );
        $this->seedEvent($this->eventId, ['startsAt' => '2030-01-16 12:00:00+00']);
    }

    protected function tearDown(): void
    {
        try {
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$this->actor->id]);
        } finally {
            parent::tearDown();
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refundWindowInstants(): iterable
    {
        yield 'микросекунда до 24 часов' => ['2030-01-15 14:59:59.999999+03', 'at_or_before_24h'];
        yield 'ровно 24 часа' => ['2030-01-15 15:00:00.000000+03', 'at_or_before_24h'];
        yield 'микросекунда после 24 часов' => ['2030-01-15 15:00:00.000001+03', 'less_than_24h'];
    }

    #[DataProvider('refundWindowInstants')]
    #[TestDox('Точное время после блокировки определяет окно 24 часов и сохраняется при flush и повторе')]
    public function testCommandOrmAndHttpRetryKeepTheSameInstant(string $now, string $window): void
    {
        $seatId = $this->seedSeat($this->eventId, $this->actor->email, $this->actor->id, [
            'status' => 'pending_payment',
            'holdCreatedAt' => '2030-01-15 11:45:00+00',
            'holdExpiresAt' => '2030-01-15 12:00:01+00',
        ]);
        $connection = DriverManager::getConnection(array_replace($this->db->getParams(), [
            'wrapperClass' => CancellationPrecisionConnection::class,
        ]), $this->db->getConfiguration());
        self::assertInstanceOf(CancellationPrecisionConnection::class, $connection);
        $connection->now = $now;
        $manager = new EntityManager($connection, self::getContainer()->get(EntityManagerInterface::class)->getConfiguration());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $registry->method('resetManager')->willReturn($manager);
        $command = new CancelRegistration(
            $registry, self::getContainer()->get(RegistrationAccess::class), new ChangeGroupPaymentComposition($manager),
            new PlanCancellationPayment(
                $registry, new PaymentRepository($connection),
                new ReserveRefundIntent($registry, new PaymentRepository($connection), new RefundRepository($connection)),
            ),
        );
        $instant = new \DateTimeImmutable($now)->setTimezone(new \DateTimeZone('UTC'));

        try {
            $result = $command->cancel($this->actor, $seatId, 'precision');
            self::assertSame(['event_locked', 'precise_clock'], $connection->clockOrder, 'Часы читаются единственный раз после блокировки события.');
            self::assertSame($instant->format('Y-m-d H:i:s.u e'), $result->cancelledAt->format('Y-m-d H:i:s.u e'));
            self::assertSame($window, $result->refundWindow->value);
            $initialDto = RegistrationCancellationOutputDTO::fromResult($result);
            self::assertSame($instant->format('Y-m-d\TH:i:s.uP'), $initialDto->cancelledAt);
            $manager->clear();

            $seat = $manager->find(Registration::class, $seatId);
            $snapshot = $manager->find(RegistrationCancellation::class, $result->cancellationId);
            self::assertInstanceOf(Registration::class, $seat);
            self::assertInstanceOf(RegistrationCancellation::class, $snapshot);
            foreach ([$seat, $snapshot] as $entity) {
                self::assertSame($instant->format('Y-m-d H:i:s.u e'), $entity->getCancelledAt()?->format('Y-m-d H:i:s.u e'));
                // Проверяем именно UPDATE DBAL-типа: временно сдвигаем поле
                // на микросекунду, затем восстанавливаем исходный факт через ORM.
                new \ReflectionProperty($entity::class, 'cancelledAt')->setValue($entity, $instant->modify('+1 microsecond')->setTimezone(new \DateTimeZone('Europe/Moscow')));
            }
            $manager->getUnitOfWork()->computeChangeSets();
            foreach ([$seat, $snapshot] as $entity) {
                self::assertArrayHasKey('cancelledAt', $manager->getUnitOfWork()->getEntityChangeSet($entity));
            }
            $manager->flush();
            $manager->clear();
            foreach ([Registration::class => $seatId, RegistrationCancellation::class => $result->cancellationId] as $class => $id) {
                $entity = $manager->find($class, $id);
                self::assertSame($instant->modify('+1 microsecond')->format('Y-m-d H:i:s.u e'), $entity->getCancelledAt()->format('Y-m-d H:i:s.u e'));
                new \ReflectionProperty($class, 'cancelledAt')->setValue($entity, $instant);
            }
            $manager->flush();
            $manager->clear();
            foreach ([Registration::class => $seatId, RegistrationCancellation::class => $result->cancellationId] as $class => $id) {
                self::assertSame($instant->format('Y-m-d H:i:s.u e'), $manager->find($class, $id)->getCancelledAt()->format('Y-m-d H:i:s.u e'));
            }
            self::assertSame([
                $instant->format('Y-m-d H:i:s.u'), $instant->format('Y-m-d H:i:s.u'),
            ], $this->db->fetchFirstColumn(
                "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM registration WHERE id = ?
                 UNION ALL SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM registration_cancellation WHERE registration_id = ?",
                [$seatId, $seatId],
            ));

            // Повтор после cutoff перечитывает
            // принятый снимок, а не пересчитывает окно по новому началу.
            $this->db->executeStatement("UPDATE event_content SET starts_at = clock_timestamp() - interval '1 day' WHERE source_id = ?", [$this->eventId]);
            foreach ([[], ['HTTP_IDEMPOTENCY_KEY' => 'precision']] as $headers) {
                $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation', server: $headers + ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
                self::assertResponseIsSuccessful();
                self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
                $body = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame((array) $initialDto, $body['cancellation']);
            }
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$seatId]));
            self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$seatId]));
        } finally {
            $manager->clear();
            $connection->close();
        }
    }

    #[TestDox('Первый HTTP-ответ и повтор совпадают при реальных часах PostgreSQL в другом поясе')]
    public function testHttpCancellationUsesUtcWithoutLosingTheDatabaseFraction(): void
    {
        $seatId = $this->seedSeat($this->eventId, $this->actor->email, $this->actor->id);
        $timezone = (string) $this->db->fetchOne('SHOW TIME ZONE');

        try {
            $this->db->executeStatement("SET TIME ZONE 'Asia/Tokyo'");
            $before = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));
            $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
            self::assertResponseIsSuccessful();
            $initial = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['cancellation'];
            $after = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));
            self::assertMatchesRegularExpression('/\.\d{6}\+00:00\z/', $initial['cancelledAt']);
            $instant = new \DateTimeImmutable($initial['cancelledAt']);
            self::assertGreaterThanOrEqual($before, $instant);
            self::assertLessThanOrEqual($after, $instant);
            self::assertSame(
                $instant->format('Y-m-d H:i:s.u'),
                $this->db->fetchOne("SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM registration WHERE id = ?", [$seatId]),
            );
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
            self::assertResponseIsSuccessful();
            self::assertSame($initial, json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['cancellation']);
        } finally {
            $this->db->fetchOne("SELECT set_config('TimeZone', ?, false)", [$timezone]);
        }
    }
}

final class CancellationPrecisionConnection extends Connection
{
    public string $now;
    /** @var list<string> */
    public array $clockOrder = [];

    public function getDatabasePlatform(): AbstractPlatform
    {
        return new TimestampPrecisionPlatform();
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $result = parent::fetchAssociative($query, $params, $types);
        if (str_contains($query, 'FROM event_content') && str_contains($query, 'FOR UPDATE')) {
            $this->clockOrder[] = 'event_locked';
        }

        return $result;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'clock_timestamp()')) {
            $this->clockOrder[] = 'SELECT clock_timestamp()' === $query ? 'precise_clock' : 'truncated_clock';

            return $this->now;
        }

        return parent::fetchOne($query, $params, $types);
    }
}
