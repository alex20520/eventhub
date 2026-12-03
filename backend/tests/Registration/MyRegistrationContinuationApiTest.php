<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\Participant;
use App\Registration\CancelRegistration;
use App\Registration\GetMyRegistration;
use App\Registration\GetMyRegistrationGroup;
use App\Registration\ListMyRegistrations;
use App\Registration\ReadRegistrationActions;
use App\Registration\RegistrationAccess;
use App\Registration\Repository\MyRegistrationRepository;
use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class MyRegistrationContinuationApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $groupId;
    private string $seatId;
    private string $siblingId;
    private string $hold;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->eventId = 'continuation/'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
        $this->authorId = $this->authenticate('author-'.$this->eventId.'@example.org');
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->hold = (new \DateTimeImmutable('+10 minutes'))->format(\DateTimeInterface::RFC3339);
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$this->hold, $this->groupId]);
        foreach (['seatId' => 'colleague', 'siblingId' => 'private'] as $property => $email) {
            $this->$property = $this->seedSeat($this->eventId, $email.'-'.$this->eventId.'@example.org', $this->authorId, ['groupId' => $this->groupId, 'status' => 'pending_payment', 'holdExpiresAt' => $this->hold]);
        }
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 100, price_currency = 'RUB' WHERE group_id = ?", [$this->groupId]);
        self::getContainer()->set('http_client', new MockHttpClient(static fn () => throw new \LogicException('GET не вызывает шлюз.')));
    }

    protected function tearDown(): void
    {
        try {
            $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$this->groupId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id = ?', [$this->groupId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE id = ?', [$this->groupId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE normalized_email LIKE ?', ['%'.$this->eventId.'@example.org']);
        } finally {
            parent::tearDown();
        }
    }

    public function testOriginalGroupAndReducedCompositionContinueWithoutWrites(): void
    {
        $this->db->executeStatement("UPDATE event_content SET title = 'Новое событие', starts_at = starts_at + interval '1 day', price_amount_minor = 9999, price_currency = 'RUB' WHERE source_id = ?", [$this->eventId]);
        $attempt = $this->seedPaymentAttempt('pending');
        $before = $this->facts();
        $this->assertContinuation(200, true, null, 1);
        self::assertSame($before, $this->facts(), 'Все GET сохраняют группу, места, попытки и ключи без изменений.');

        $this->client->request('POST', '/api/v1/registrations/'.$this->siblingId.'/cancellation');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $before = $this->facts();
        $this->assertContinuation(100, true, null, 2);
        $status = $this->get('/api/v1/registration-groups/'.$this->groupId.'/payment-status', 'GroupPaymentStatusResponse');
        self::assertNull($status['offer'], 'Старая ссылка после отмены части мест не предлагается.');
        self::assertSame($attempt, $status['payment']['paymentId']);
        self::assertSame($before, $this->facts());

        $this->client->request('POST', '/api/v1/registrations/'.$this->seatId.'/cancellation');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertContinuation(0, false, 'no_pending_seats', 3);
    }

    public static function deniedStates(): iterable
    {
        yield 'истёк исходный срок без worker' => ['expired', 'hold_expired'];
        yield 'все места отменены' => ['cancelled', 'no_pending_seats'];
        yield 'оплата учтена' => ['accounted', 'payment_already_accounted'];
        yield 'created старой версии' => ['created', 'awaiting_reconciliation'];
        yield 'uncertain старой версии' => ['uncertain', 'awaiting_reconciliation'];
        yield 'известный успех ещё не применён' => ['succeeded', 'awaiting_reconciliation'];
        yield 'подписанный успех уже в inbox' => ['signed', 'awaiting_reconciliation'];
        yield 'бесплатная группа' => ['free', 'free'];
    }

    #[DataProvider('deniedStates')]
    public function testPaymentRestrictionsInEveryPersonalGet(string $state, string $reason): void
    {
        if ('expired' === $state) {
            $this->hold = (new \DateTimeImmutable('-1 minute'))->format(\DateTimeInterface::RFC3339);
            $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$this->hold, $this->groupId]);
            $this->db->executeStatement("UPDATE registration SET hold_created_at = clock_timestamp() - interval '15 minutes', hold_expires_at = ? WHERE group_id = ?", [$this->hold, $this->groupId]);
        } elseif ('cancelled' === $state) {
            $this->db->executeStatement("UPDATE registration SET status = 'cancelled' WHERE group_id = ?", [$this->groupId]);
        } elseif ('free' === $state) {
            $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = NULL WHERE id = ?', [$this->groupId]);
            $this->db->executeStatement("UPDATE registration SET status = 'confirmed', price_amount_minor = 0, price_currency = NULL, hold_created_at = NULL, hold_expires_at = NULL WHERE group_id = ?", [$this->groupId]);
        } else {
            $id = $this->seedPaymentAttempt(in_array($state, ['accounted', 'signed'], true) ? 'succeeded' : $state);
            if ('signed' === $state) {
                $this->db->executeStatement("UPDATE payment SET status = 'failed' WHERE id = ?", [$id]);
                $this->db->executeStatement("INSERT INTO payment_webhook (id, payment_id, processing_status, event_type, gateway_event_id, gateway_payment_id, payload_hash, raw_body) VALUES (gen_random_uuid(), ?, 'received', 'payment.succeeded', ?, ?, ?, 'private-webhook')", [$id, 'event-'.$id, 'gateway-'.$id, str_repeat('a', 64)]);
            }
            if ('accounted' === $state) {
                $this->db->executeStatement('UPDATE payment SET accounted_at = clock_timestamp(), captured_at = clock_timestamp() WHERE id = ?', [$id]);
            }
            $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$this->groupId]);
        }
        $before = $this->facts();
        $this->assertContinuation(in_array($state, ['expired', 'cancelled', 'free'], true) ? 0 : 200, false, $reason, in_array($state, ['expired', 'cancelled', 'free'], true) ? 1 : 2);
        self::assertSame($before, $this->facts());
    }

    public function testEventLinksUseCurrentCatalogAndColleagueCannotReadGroupPayment(): void
    {
        $seat = $this->get('/api/v1/ru/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration'];
        $this->client->request('GET', $seat['event']['url']);
        self::assertResponseIsSuccessful();
        $event = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->eventId, $event['event']['sourceId']);

        $this->db->executeStatement('UPDATE event_content SET published = false WHERE source_id = ?', [$this->eventId]);
        $this->db->executeStatement("UPDATE event_translation SET title = 'Актуальное название' WHERE event_id = ?", [$this->eventId]);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 9007199254740993 WHERE id = ?", [$this->seatId]);
        $this->assertContinuation('9007199254741093', true, null, 1);
        $this->authenticate('colleague-'.$this->eventId.'@example.org', ['ROLE_PARTICIPANT', 'ROLE_ADMIN', 'ROLE_ORGANIZER']);
        foreach (['ru', 'en'] as $locale) {
            $seat = $this->get('/api/v1/'.$locale.'/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration'];
            self::assertFalse($seat['isGroupAuthor']);
            self::assertNull($seat['actions']['pay']);
            self::assertSame('Актуальное название', $seat['event']['title']);
            self::assertFalse($seat['event']['published']);
            self::assertSame('/api/v1/'.$locale.'/events/'.rawurlencode($this->eventId), $seat['event']['url']);
            $list = $this->get('/api/v1/'.$locale.'/me/registrations?period=all', 'MyRegistrationsResponse');
            self::assertSame(1, $list['pagination']['totalItems']);
            self::assertNull($list['items'][0]['actions']['pay']);
            $this->client->request('GET', $seat['event']['url']);
            self::assertResponseStatusCodeSame(200);
            $details = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('unpublished', $details['status']);
            self::assertSame($this->eventId, $details['event']['sourceId']);
        }
        foreach (['/api/v1/ru/me/registration-groups/', '/api/v1/registration-groups/'] as $prefix) {
            $this->client->request('GET', $prefix.$this->groupId.('/api/v1/registration-groups/' === $prefix ? '/payment-status' : ''));
            self::assertSame(404, $this->client->getResponse()->getStatusCode());
        }
    }

    public static function snapshotViews(): iterable
    {
        foreach (['list', 'details', 'group'] as $view) {
            yield $view => [$view, false];
            yield $view.' READ COMMITTED' => [$view, true];
        }
    }

    #[DataProvider('snapshotViews')]
    public function testConcurrentCancellationKeepsPaymentInThePersonalSqlSnapshot(string $view, bool $transaction): void
    {
        $connection = DriverManager::getConnection(array_replace($this->db->getParams(), ['wrapperClass' => ContinuationSnapshotConnection::class]));
        $manager = new EntityManager($connection, self::getContainer()->get(EntityManagerInterface::class)->getConfiguration());
        $repository = new MyRegistrationRepository($manager);
        $actions = self::getContainer()->get(ReadRegistrationActions::class);
        $access = self::getContainer()->get(RegistrationAccess::class);
        self::getContainer()->set(GetMyRegistration::class, new GetMyRegistration($repository, $access, $actions));
        self::getContainer()->set(ListMyRegistrations::class, new ListMyRegistrations($repository, $actions));
        self::getContainer()->set(GetMyRegistrationGroup::class, new GetMyRegistrationGroup($repository, $access, $actions));
        self::assertInstanceOf(ContinuationSnapshotConnection::class, $connection);
        $connection->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);
        if ($transaction) {
            $connection->beginTransaction();
        }
        $committed = false;
        $connection->afterProjection = function () use (&$committed): void {
            self::getContainer()->get(CancelRegistration::class)->cancel(new Participant($this->authorId, 'author-'.$this->eventId.'@example.org', ['ROLE_PARTICIPANT'], 'test', ''), $this->siblingId);
            $committed = true;
        };
        [$path, $schema] = match ($view) {
            'list' => ['/api/v1/ru/me/registrations?period=all', 'MyRegistrationsResponse'],
            'details' => ['/api/v1/ru/me/registrations/'.$this->seatId, 'MyRegistrationResponse'],
            'group' => ['/api/v1/ru/me/registration-groups/'.$this->groupId, 'MyRegistrationGroupResponse'],
        };
        $seatFrom = static fn (array $body): array => match ($view) {
            'list' => $body['items'][0],
            'details' => $body['registration'],
            'group' => $body['group']['seats'][0],
        };
        try {
            $first = $seatFrom($this->get($path, $schema));
            self::assertTrue($committed);
            self::assertSame(200, $first['actions']['pay']['amountMinor']);
            self::assertSame(1, $first['actions']['pay']['paymentVersion']);
            $next = $seatFrom($this->get($path, $schema));
            self::assertSame(100, $next['actions']['pay']['amountMinor']);
            self::assertSame(2, $next['actions']['pay']['paymentVersion']);
            self::assertSame($transaction ? 1 : 0, $connection->getTransactionNestingLevel());
            self::assertSame('read committed', $connection->fetchOne('SHOW transaction_isolation'));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
    }

    private function assertContinuation(int|string $amount, bool $allowed, ?string $reason, int $version): void
    {
        foreach (['ru', 'en'] as $locale) {
            $details = $this->get('/api/v1/'.$locale.'/me/registrations/'.$this->seatId, 'MyRegistrationResponse')['registration'];
            $list = $this->get('/api/v1/'.$locale.'/me/registrations?period=all', 'MyRegistrationsResponse');
            $group = $this->get('/api/v1/'.$locale.'/me/registration-groups/'.$this->groupId, 'MyRegistrationGroupResponse')['group'];
            self::assertSame(2, $list['pagination']['totalItems']);
            foreach ([$details, ...$list['items'], ...$group['seats']] as $seat) {
                $pay = $seat['actions']['pay'];
                self::assertSame($allowed, $pay['allowed']);
                self::assertSame($reason, $pay['reason']);
                self::assertSame($this->groupId, $pay['groupId']);
                self::assertSame($version, $pay['paymentVersion']);
                self::assertSame($amount, $pay['amountMinor']);
                self::assertSame('free' === $reason ? null : $this->hold, $pay['holdExpiresAt']);
                self::assertSame('/api/v1/registration-groups/'.$this->groupId.'/payment-status', $pay['paymentStatusUrl']);
            }
            self::assertSame($details['event'], $group['event']);
            self::assertSame($details['actions']['pay']['amountMinor'], $group['amountMinor']);
            self::assertSame(9007199254740993 === (int) $details['amountMinor'] ? '9007199254740993' : ('free' === $reason ? 0 : 100), $details['amountMinor']);
        }
    }

    private function seedPaymentAttempt(string $status): string
    {
        return (string) $this->db->fetchOne("INSERT INTO payment (id, group_id, payment_version, attempt_number, status, offered, hold_expires_at, amount_minor, currency, idempotency_key, request_body, review_status, gateway_payment_id, redirect_url) VALUES (gen_random_uuid(), ?, 1, 1, ?, true, ?, 200, 'RUB', 'private-key', 'private-body', 'not_required', 'gateway-private', 'https://gateway.invalid/old') RETURNING id", [$this->groupId, $status, $this->hold]);
    }

    private function authenticate(string $email, array $roles = ['ROLE_PARTICIPANT']): string
    {
        $id = $this->seedUser($email);
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [json_encode($roles, JSON_THROW_ON_ERROR), $id]);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$id, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);

        return $id;
    }

    private function get(string $path, string $schema): array
    {
        $this->client->request('GET', $path);
        $response = $this->client->getResponse();
        $this->assertJsonResponse($response, 200, $schema);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach (['private-key', 'private-body', 'private-webhook', 'gateway-private'] as $private) {
            self::assertStringNotContainsString($private, $response->getContent());
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function facts(): array
    {
        return [
            $this->db->fetchAllAssociative('SELECT * FROM registration_group WHERE id = ?', [$this->groupId]),
            $this->db->fetchAllAssociative('SELECT * FROM registration WHERE group_id = ? ORDER BY id', [$this->groupId]),
            $this->db->fetchAllAssociative('SELECT id, status, offered, updated_at FROM payment WHERE group_id = ? ORDER BY id', [$this->groupId]),
            $this->db->fetchAllAssociative('SELECT * FROM registration_request_key WHERE group_id = ? ORDER BY id', [$this->groupId]),
        ];
    }
}

final class ContinuationSnapshotConnection extends Connection
{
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
}
