<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Признак доступности сводки в рабочих списках')]
final class ManagementFeatureHintApiTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private const string FLAG = 'EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED';
    private KernelBrowser $client;
    private string $event;
    private string $otherEvent;
    private string $seat;
    private string $source;
    private array $actors = [];
    private array $originalEnv;
    private array $originalServer;
    private string|false $originalProcess;

    protected function setUp(): void
    {
        $this->originalEnv = array_intersect_key($_ENV, [self::FLAG => true]);
        $this->originalServer = array_intersect_key($_SERVER, [self::FLAG => true]);
        $this->originalProcess = getenv(self::FLAG);
        $this->applyConfiguration(true);
        $this->event = 'hint-'.bin2hex(random_bytes(8));
        $this->otherEvent = $this->event.'-unassigned';
        $this->source = (string) random_int(1000000000, PHP_INT_MAX);
        foreach (['organizer', 'admin'] as $scope) {
            $user = $this->seedUser("$scope-{$this->event}@example.test");
            $token = bin2hex(random_bytes(32));
            $this->db->update('identity_user', [
                'roles' => json_encode(['ROLE_'.strtoupper($scope)]),
                'organizer_source_id' => 'organizer' === $scope ? $this->source : null,
            ], ['id' => $user]);
            $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at)
                VALUES(gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
            $this->actors[$scope] = ['id' => $user, 'token' => $token];
        }
        $this->import(1, $this->source);
        $this->seedEvent($this->otherEvent);
        $this->seat = $this->seedSeat($this->event, "seat-{$this->event}@example.test", $this->actors['admin']['id']);
        $this->db->update('event_content', ['sync_status' => 'sync_conflict'], ['source_id' => $this->event]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db, $this->event)) {
                foreach ([$this->event, $this->otherEvent] as $event) {
                    foreach (['export_audit', 'registration_group', 'event_content'] as $table) {
                        $this->db->delete($table, ['event_content' === $table ? 'source_id' : 'event_id' => $event]);
                    }
                }
                foreach ($this->actors as $actor) {
                    $this->db->delete('identity_user', ['id' => $actor['id']]);
                }
            }
        } finally {
            parent::tearDown();
            unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);
            $_ENV = array_replace($_ENV, $this->originalEnv);
            $_SERVER = array_replace($_SERVER, $this->originalServer);
            putenv(false === $this->originalProcess ? self::FLAG : self::FLAG.'='.$this->originalProcess);
        }
    }

    #[DataProvider('flags')]
    #[TestDox('Оба рабочих списка используют флаг и актуальную роль сотрудника при прежнем токене')]
    public function testFlagAndRoleDetermineHints(bool $enabled): void
    {
        $this->applyConfiguration($enabled);
        foreach (['organizer', 'admin'] as $scope) {
            $this->assertHints($scope, false);
            $this->employee($scope, true);
            $this->assertHints($scope, $enabled);
            $this->assertSummary($scope, $enabled ? 200 : 404, $enabled ? null : 'feature_not_available');
            $this->employee($scope, false);
            $this->assertHints($scope, false);
            $this->assertSummary($scope, $enabled ? 403 : 404, $enabled ? 'feature_access_denied' : 'feature_not_available');
        }
    }

    #[TestDox('Применённое выключение флага меняет прежний true и закрывает прямой метод с прежними сессиями')]
    public function testAppliedConfigurationChangesHintsAndSummary(): void
    {
        foreach (['organizer', 'admin'] as $scope) {
            $this->employee($scope, true);
        }
        foreach ([true, false, true, false] as $enabled) {
            $this->applyConfiguration($enabled);
            foreach (['organizer', 'admin'] as $scope) {
                $this->assertHints($scope, $enabled);
                $this->assertSummary($scope, $enabled ? 200 : 404, $enabled ? null : 'feature_not_available');
            }
        }
    }

    #[TestDox('Импорт снятия назначения отменяет прежний true; администратор-сотрудник не требует назначения')]
    public function testCurrentAssignmentAndBaseRoleAreRequired(): void
    {
        $this->employee('organizer', true);
        $this->employee('admin', true);
        $this->assertHints('organizer', true);
        $this->assertSummary('organizer', 200);
        $this->import(2, null);
        $events = $this->json('organizer', '/api/v1/organizer/events?page_size=2147483647', 'ManagementEvents');
        self::assertNotContains($this->event, array_column($events['items'], 'eventId'));
        $this->error('organizer', "/api/v1/organizer/events/{$this->event}/participants", 403, 'forbidden');
        $this->assertSummary('organizer', 403, 'feature_access_denied');
        $this->assertHints('admin', true);
        $this->assertSummary('admin', 200);
        $this->import(3, $this->source);
        $this->assertHints('organizer', true);
        $this->db->update('identity_user', ['roles' => '["ROLE_EMPLOYEE"]'], ['id' => $this->actors['organizer']['id']]);
        $this->error('organizer', '/api/v1/organizer/events', 403, 'forbidden');
        $this->assertSummary('organizer', 403, 'feature_access_denied');
    }

    #[DataProvider('ordinaryAccess')]
    #[TestDox('Обычные списки, предупреждение, CSV и история сохраняют базовые права без предварительной функции')]
    public function testMandatoryOperationsRemainIndependent(string $scope, bool $enabled): void
    {
        $this->applyConfiguration($enabled);
        $this->assertHints($scope, false);
        $participants = $this->json($scope, "/api/v1/$scope/events/{$this->event}/participants", 'ManagementParticipants');
        self::assertSame($this->seat, $participants['items'][0]['registrationId']);
        self::assertSame('capacity_conflict', $participants['event']['warning']['code']);
        self::assertSame(0, $participants['event']['availability']['availableSeats']);
        $this->assertSummary($scope, $enabled ? 403 : 404, $enabled ? 'feature_access_denied' : 'feature_not_available');

        $this->request($scope, "/api/v1/$scope/events/{$this->event}/participants/export");
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        self::assertStringStartsWith('attachment;', $this->client->getResponse()->headers->get('Content-Disposition', ''));
        $this->assertPrivate();
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $this->client->getInternalResponse()->getContent());
            rewind($stream);
            self::assertSame(['e-mail', 'имя', 'дата записи', 'статус записи'], fgetcsv($stream, separator: ';', escape: ''));
            self::assertSame("seat-{$this->event}@example.test", fgetcsv($stream, separator: ';', escape: '')[0]);
            self::assertFalse(fgetcsv($stream, separator: ';', escape: ''));
        } finally {
            fclose($stream);
        }
        $history = "/api/v1/admin/registrations/{$this->seat}/history";
        if ('admin' === $scope) {
            $body = $this->json($scope, $history, 'RegistrationHistoryPage');
            self::assertSame($this->seat, $body['registration']['registrationId']);
        } else {
            $this->error($scope, $history, 403, 'forbidden');
        }
    }

    public static function flags(): iterable
    {
        yield 'флаг включён' => [true];
        yield 'флаг выключен' => [false];
    }

    public static function ordinaryAccess(): iterable
    {
        foreach (['organizer', 'admin'] as $scope) {
            foreach ([true, false] as $enabled) {
                yield $scope.' / '.($enabled ? 'включён' : 'выключен') => [$scope, $enabled];
            }
        }
    }

    private function assertHints(string $scope, bool $expected): void
    {
        $events = $this->json($scope, "/api/v1/$scope/events?page_size=2147483647", 'ManagementEvents');
        $items = array_column($events['items'], null, 'eventId');
        self::assertSame(['occupancySummaryAvailable' => $expected], $items[$this->event]['features']);
        if ('admin' === $scope) {
            self::assertSame(['occupancySummaryAvailable' => $expected], $items[$this->otherEvent]['features']);
        } else {
            self::assertArrayNotHasKey($this->otherEvent, $items);
        }
        $participants = $this->json($scope, "/api/v1/$scope/events/{$this->event}/participants", 'ManagementParticipants');
        self::assertSame(['occupancySummaryAvailable' => $expected], $participants['event']['features']);
    }

    private function assertSummary(string $scope, int $status, ?string $code = null): void
    {
        $path = "/api/v1/events/{$this->event}/occupancy-summary";
        if (200 === $status) {
            $this->json($scope, $path, 'EmployeeOccupancySummary');
        } else {
            $this->error($scope, $path, $status, $code);
        }
    }

    private function employee(string $scope, bool $employee): void
    {
        $roles = ['ROLE_'.strtoupper($scope), ...($employee ? ['ROLE_EMPLOYEE'] : [])];
        $this->db->update('identity_user', ['roles' => json_encode($roles)], ['id' => $this->actors[$scope]['id']]);
    }

    private function json(string $scope, string $path, string $schema): array
    {
        $this->request($scope, $path);
        $this->assertJsonResponse($this->client->getResponse(), 200, $schema);
        $this->assertPrivate();
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function error(string $scope, string $path, int $status, string $code): void
    {
        $this->request($scope, $path);
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        self::assertSame($code, json_decode($this->client->getResponse()->getContent(), true)['error']['code']);
        $this->assertPrivate();
    }

    private function request(string $scope, string $path): void
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->actors[$scope]['token']]);
    }

    private function assertPrivate(): void
    {
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    private function applyConfiguration(bool $enabled): void
    {
        self::ensureKernelShutdown();
        $_ENV[self::FLAG] = $_SERVER[self::FLAG] = $enabled ? 'true' : 'false';
        putenv(self::FLAG.'='.($enabled ? 'true' : 'false'));
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
    }

    private function import(int $version, ?string $organizer): void
    {
        $snapshot = [
            'sourceId' => $this->event, 'sourceVersion' => $version, 'published' => true,
            'startsAt' => '2030-01-01T12:00:00+00:00', 'timezone' => 'Europe/Moscow', 'capacity' => 10,
            'organizerId' => $organizer, 'speakers' => [],
            'translations' => ['ru' => ['title' => 'Рабочее событие', 'description' => '']],
        ];
        $source = new BitrixEventSource(new MockHttpClient(new MockResponse(json_encode(['schemaVersion' => 2, 'items' => [$snapshot]], JSON_THROW_ON_ERROR))), 'https://bitrix.example.test/events', 'test-key');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $result = (new SyncEvents($source, new ImportEvent($em), $em))->sync();
        self::assertSame(0, $result->invalid);
        self::assertSame(1, $result->applied);
    }
}
