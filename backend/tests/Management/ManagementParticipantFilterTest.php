<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\ParticipantStatusFilter;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Общий фильтр статуса списка участников и CSV')]
final class ManagementParticipantFilterTest extends WebTestCase
{
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $event;
    private string $actor;
    private array $expected;

    public function testDefaultAllAndCanonicalSelection(): void
    {
        self::assertSame(['confirmed'], ParticipantStatusFilter::parse());
        self::assertSame(['confirmed', 'pending_payment', 'expired', 'cancelled'], ParticipantStatusFilter::parse('all'));
        self::assertSame(['pending_payment', 'cancelled'], ParticipantStatusFilter::parse('cancelled,pending_payment,cancelled'));
    }

    public function testRejectsMalformedSelectionAsAWhole(): void
    {
        foreach ([['confirmed'], '', 'confirmed,', ',expired', 'confirmed,,expired', 'unknown', 'confirmed,unknown', 'confirmed,all', 'all,expired', 'all,all', null] as $invalid) {
            self::assertNull(ParticipantStatusFilter::parse($invalid));
        }
    }

    #[TestDox('Оба рабочих API одинаково фильтруют список и CSV, удаляют повторы и сохраняют записи и историю')]
    public function testListsAndCsvUseTheSameEffectiveSelectionWithoutMutatingRegistrations(): void
    {
        $this->seedFilterFixture();
        $before = $this->snapshot();
        foreach (['admin', 'organizer'] as $scope) {
            $path = "/api/v1/$scope/events/{$this->event}/participants";
            foreach ([null, 'confirmed', 'pending_payment', 'expired', 'cancelled', 'expired,pending_payment', 'cancelled,pending_payment,cancelled', 'all'] as $filter) {
                $query = null === $filter ? '' : '?'.http_build_query(['status' => $filter]);
                $statuses = match ($filter) {
                    null, 'confirmed' => ['confirmed'],
                    'pending_payment' => ['pending_payment'],
                    'expired' => ['expired'],
                    'cancelled' => ['cancelled'],
                    'expired,pending_payment' => ['pending_payment', 'expired'],
                    'cancelled,pending_payment,cancelled' => ['pending_payment', 'cancelled'],
                    'all' => ['confirmed', 'pending_payment', 'expired', 'cancelled'],
                };
                $expected = array_filter($this->expected, static fn (string $status): bool => in_array($status, $statuses, true));
                $context = "$scope status=".($filter ?? '(default)');
                $audits = $this->db->fetchOne('SELECT count(*) FROM export_audit WHERE event_id = ?', [$this->event]);
                $this->client->request('GET', $path.$query);
                self::assertResponseStatusCodeSame(200);
                $body = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(count($expected), $body['pagination']['totalItems'], $context);
                $actual = array_column($body['items'], 'status', 'participantEmail');
                ksort($actual);
                self::assertSame($expected, $actual, $context);
                self::assertSame($audits, $this->db->fetchOne('SELECT count(*) FROM export_audit WHERE event_id = ?', [$this->event]));
                self::assertSame($before, $this->snapshot(), $context);

                $this->client->request('GET', $path.'/export'.$query);
                self::assertResponseStatusCodeSame(200);
                self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
                $stream = fopen('php://temp', 'w+b');
                try {
                    fwrite($stream, $this->client->getInternalResponse()->getContent());
                    rewind($stream);
                    self::assertSame(['e-mail', 'имя', 'дата записи', 'статус записи'], fgetcsv($stream, separator: ';', escape: ''));
                    $actual = [];
                    while (false !== ($row = fgetcsv($stream, separator: ';', escape: ''))) {
                        self::assertArrayNotHasKey($row[0], $actual, $context);
                        $actual[$row[0]] = $row[3];
                    }
                    ksort($actual);
                    self::assertSame($expected, $actual, $context);
                } finally {
                    fclose($stream);
                }
                self::assertSame($before, $this->snapshot(), $context);
                $audit = $this->db->fetchAssociative('SELECT statuses, row_count, state FROM export_audit WHERE event_id = ? ORDER BY requested_at DESC, id DESC LIMIT 1', [$this->event]);
                self::assertSame(implode(',', $statuses), $audit['statuses'], $context);
                self::assertEquals(count($expected), $audit['row_count'], $context);
                self::assertSame('generated', $audit['state'], $context);
            }
        }
    }

    #[TestDox('Массив, пустой или неизвестный элемент и all в смеси дают 422 на списке и CSV без частичной выдачи')]
    public function testBothHttpOperationsRejectMalformedFilters(): void
    {
        $this->seedFilterFixture();
        $before = $this->snapshot();
        foreach (['status[]=confirmed', 'status[key]=confirmed', 'status=', 'status=unknown', 'status=confirmed,unknown', 'status=confirmed,', 'status=,expired', 'status=confirmed,,expired', 'status=all,expired', 'status=confirmed,all', 'status=all,all'] as $query) {
            foreach (['admin', 'organizer'] as $scope) {
                foreach (['', '/export'] as $operation) {
                    $this->client->request('GET', "/api/v1/$scope/events/{$this->event}/participants$operation?$query");
                    self::assertResponseStatusCodeSame(422);
                    $response = $this->client->getResponse();
                    self::assertResponseHeaderSame('Content-Type', 'application/json');
                    self::assertFalse($response->headers->has('Content-Disposition'));
                    $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame('invalid_management_query', $body['error']['code']);
                    self::assertArrayNotHasKey('items', $body);
                }
            }
        }
        self::assertEquals(0, $this->db->fetchOne('SELECT count(*) FROM export_audit WHERE event_id = ?', [$this->event]));
        self::assertSame($before, $this->snapshot());
    }

    #[TestDox('SQL-проекция истекает точно на holdExpiresAt, сохраняя pending_payment в БД без перехода истории')]
    public function testEffectiveSqlUsesInclusiveExpiryAtOneReadingInstant(): void
    {
        $this->seedFilterFixture();
        $before = $this->snapshot();
        $deadline = new \DateTimeImmutable('2020-01-01T00:00:00+00:00');
        foreach (['-1 microsecond' => 'pending_payment', '+0 microseconds' => 'expired', '+1 microsecond' => 'expired'] as $offset => $status) {
            $effective = ParticipantStatusFilter::effectiveSql(':at');
            $rows = $this->db->fetchAllAssociative("SELECT participant_email_snapshot AS email, $effective AS effective_status
                FROM registration WHERE event_id = :event ORDER BY participant_email_snapshot", [
                'at' => $deadline->modify($offset)->format('Y-m-d H:i:s.uP'),
                'event' => $this->event,
            ]);
            $expected = $this->expected;
            $expected['lapsed@example.test'] = $status;
            self::assertSame($expected, array_column($rows, 'effective_status', 'email'), $offset);
            self::assertSame($before, $this->snapshot(), $offset);
        }
    }

    private function seedFilterFixture(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->event = 'filter-'.bin2hex(random_bytes(8));
        $this->actor = $this->seedUser("{$this->event}@example.test");
        $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN","ROLE_ORGANIZER"]', 'organizer_source_id' => $this->event], ['id' => $this->actor]);
        $token = bin2hex(random_bytes(32));
        $this->db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
            VALUES (gen_random_uuid(), ?, ?, now() + interval '1 hour')", [$this->actor, hash('sha256', $token)]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
        $this->seedEvent($this->event);
        $this->db->insert('organizer_assignment', ['event_id' => $this->event, 'organizer_source_id' => $this->event]);
        $this->expected = [];
        foreach (['confirmed', 'pending_payment', 'expired', 'cancelled', 'lapsed'] as $kind) {
            $held = in_array($kind, ['pending_payment', 'lapsed'], true);
            $seat = $this->seedSeat($this->event, "$kind@example.test", $this->actor, [
                'status' => $held ? 'pending_payment' : $kind,
                'holdCreatedAt' => '2019-12-31T23:45:00+00:00',
                'holdExpiresAt' => $held ? ('lapsed' === $kind ? '2020-01-01T00:00:00+00:00' : '2099-01-01T00:00:00+00:00') : null,
            ]);
            $this->db->executeStatement("INSERT INTO registration_history (id, registration_id, to_status, actor_id, occurred_at)
                VALUES (gen_random_uuid(), ?, ?, ?, now())", [$seat, $held ? 'pending_payment' : $kind, $this->actor]);
            $this->expected["$kind@example.test"] = 'lapsed' === $kind ? 'expired' : $kind;
        }
        ksort($this->expected);
    }

    private function snapshot(): array
    {
        return [
            $this->db->fetchAllAssociative('SELECT * FROM event_content WHERE source_id = ?', [$this->event]),
            $this->db->fetchAllAssociative('SELECT * FROM registration_group WHERE event_id = ? ORDER BY id', [$this->event]),
            $this->db->fetchAllAssociative('SELECT * FROM registration WHERE event_id = ? ORDER BY id', [$this->event]),
            $this->db->fetchAllAssociative('SELECT h.* FROM registration_history h JOIN registration r ON r.id = h.registration_id WHERE r.event_id = ? ORDER BY h.id', [$this->event]),
            $this->db->fetchAllAssociative('SELECT c.* FROM registration_cancellation c JOIN registration r ON r.id = c.registration_id WHERE r.event_id = ? ORDER BY c.cancellation_id', [$this->event]),
        ];
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db, $this->event)) {
                foreach (['export_audit', 'registration', 'registration_group', 'organizer_assignment', 'event_translation'] as $table) {
                    $this->db->delete($table, ['event_id' => $this->event]);
                }
                $this->db->delete('event_content', ['source_id' => $this->event]);
                $this->db->delete('identity_user', ['id' => $this->actor]);
            }
        } finally {
            parent::tearDown();
        }
    }
}
