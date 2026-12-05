<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Identity\EmployeeFeatureAccess;
use App\Identity\EmployeeFeatureAccessDecision as Decision;
use App\Identity\Participant;
use App\Identity\Repository\OrganizerAssignmentRepository;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Политика сводки: серверный флаг, сотрудник и актуальное право на событие')]
final class EmployeeFeatureAccessTest extends WebTestCase
{
    use RegistrationFixtures;

    private KernelBrowser $client;
    private OrganizerAssignmentRepository $assignments;
    private string $eventId;
    private string $sourceId;
    private array $actors = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->assignments = self::getContainer()->get(OrganizerAssignmentRepository::class);
        $this->eventId = 'employee-access-'.bin2hex(random_bytes(8));
        $this->sourceId = (string) random_int(1000000000, PHP_INT_MAX);
        $this->import(1, $this->sourceId);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db, $this->eventId)) {
                $this->db->delete('event_content', ['source_id' => $this->eventId]);
                foreach ($this->actors as $actor) {
                    $this->db->delete('identity_user', ['id' => $actor['id']]);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('eligibility')]
    #[TestDox('Каждое условие допуска необходимо; администратору-сотруднику назначение не требуется')]
    public function testEligibility(bool $enabled, array $roles, string $mapping, Decision $expected): void
    {
        $this->actor('current', $roles, match ($mapping) {
            'assigned' => $this->sourceId,
            'other' => $this->sourceId.'0',
            default => null,
        });
        $user = $this->authenticate('current');
        $access = new EmployeeFeatureAccess($this->assignments, $enabled);

        self::assertSame($expected, $access->decide($user, $this->eventId));
        self::assertSame(Decision::Allowed === $expected, $access->isAvailable($user, $this->eventId));
    }

    public static function eligibility(): iterable
    {
        yield 'назначенный организатор-сотрудник' => [true, ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'assigned', Decision::Allowed];
        yield 'флаг выключен у назначенного сотрудника' => [false, ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'assigned', Decision::Unavailable];
        yield 'флаг выключен у администратора-сотрудника' => [false, ['ROLE_ADMIN', 'ROLE_EMPLOYEE'], 'none', Decision::Unavailable];
        yield 'назначенный организатор без роли сотрудника' => [true, ['ROLE_ORGANIZER'], 'assigned', Decision::Denied];
        yield 'администратор без роли сотрудника' => [true, ['ROLE_ADMIN'], 'none', Decision::Denied];
        yield 'сотрудник с назначением без роли организатора' => [true, ['ROLE_EMPLOYEE'], 'assigned', Decision::Denied];
        yield 'сотрудник без базового права' => [true, ['ROLE_EMPLOYEE'], 'none', Decision::Denied];
        yield 'организатор-сотрудник назначен на чужое событие' => [true, ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'other', Decision::Denied];
        yield 'организатор-сотрудник без доверенной связи' => [true, ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'none', Decision::Denied];
        yield 'администратор-сотрудник без назначения' => [true, ['ROLE_ADMIN', 'ROLE_EMPLOYEE'], 'none', Decision::Allowed];
        yield 'администратор также организатор без назначения' => [true, ['ROLE_ADMIN', 'ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'other', Decision::Allowed];
        yield 'участник с назначением без служебных ролей' => [true, [], 'assigned', Decision::Denied];
    }

    #[TestDox('Политика закрыта по умолчанию; сессия проверяется прежде флага, а роли прежде существования события')]
    public function testDefaultAndDecisionOrder(): void
    {
        $this->actor('admin', ['ROLE_ADMIN', 'ROLE_EMPLOYEE']);
        $user = $this->authenticate('admin');
        $disabled = new EmployeeFeatureAccess($this->assignments);
        $enabled = new EmployeeFeatureAccess($this->assignments, true);

        self::assertSame(Decision::Unauthorized, $disabled->decide(null, $this->eventId));
        self::assertSame(Decision::Unauthorized, $enabled->decide(null, $this->eventId));
        self::assertSame(Decision::Unavailable, $disabled->decide($user, $this->eventId));
        self::assertFalse($disabled->isAvailable($user, $this->eventId));
        self::assertSame(Decision::Unavailable, $disabled->decide($user, 'missing-'.$this->eventId));
        self::assertSame(Decision::EventNotFound, $enabled->decide($user, 'missing-'.$this->eventId));
        self::assertFalse($enabled->isAvailable($user, 'missing-'.$this->eventId));

        $this->actor('organizer', ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], $this->sourceId);
        self::assertSame(Decision::EventNotFound, $enabled->decide($this->authenticate('organizer'), 'missing-'.$this->eventId));
        $this->actor('ordinary', ['ROLE_ADMIN']);
        self::assertSame(Decision::Denied, $enabled->decide($this->authenticate('ordinary'), 'missing-'.$this->eventId));
    }

    #[DataProvider('revokedRoles')]
    #[TestDox('Отзыв роли сотрудника, организатора или администратора применяется с прежним Bearer-токеном')]
    public function testRoleRevocationUsesCurrentSessionRoles(array $roles, array $remaining): void
    {
        $this->actor('current', $roles, $this->sourceId);
        $access = new EmployeeFeatureAccess($this->assignments, true);
        self::assertTrue($access->isAvailable($this->authenticate('current'), $this->eventId));

        $this->db->update('identity_user', ['roles' => json_encode($remaining, JSON_THROW_ON_ERROR)], ['id' => $this->actors['current']['id']]);

        self::assertSame(Decision::Denied, $access->decide($this->authenticate('current'), $this->eventId));
    }

    public static function revokedRoles(): iterable
    {
        yield 'у организатора отозвана роль сотрудника' => [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], ['ROLE_ORGANIZER']];
        yield 'у сотрудника отозвана роль организатора' => [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], ['ROLE_EMPLOYEE']];
        yield 'у администратора отозвана роль сотрудника' => [['ROLE_ADMIN', 'ROLE_EMPLOYEE'], ['ROLE_ADMIN']];
        yield 'у сотрудника отозвана роль администратора' => [['ROLE_ADMIN', 'ROLE_EMPLOYEE'], ['ROLE_EMPLOYEE']];
    }

    #[TestDox('Принятый импорт передаёт и снимает доступ с прежними токенами; старая версия его не возвращает')]
    public function testAssignmentChangesUseTheSameSessions(): void
    {
        $this->actor('first', ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], $this->sourceId);
        $otherSource = $this->sourceId.'0';
        $this->actor('second', ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], $otherSource);
        $access = new EmployeeFeatureAccess($this->assignments, true);
        self::assertTrue($access->isAvailable($this->authenticate('first'), $this->eventId));
        self::assertFalse($access->isAvailable($this->authenticate('second'), $this->eventId));

        $this->import(2, $otherSource);
        self::assertSame(Decision::Denied, $access->decide($this->authenticate('first'), $this->eventId));
        self::assertTrue($access->isAvailable($this->authenticate('second'), $this->eventId));
        $this->import(1, $this->sourceId, stale: true);
        self::assertFalse($access->isAvailable($this->authenticate('first'), $this->eventId));
        self::assertTrue($access->isAvailable($this->authenticate('second'), $this->eventId));

        $this->import(3, null);
        self::assertFalse($access->isAvailable($this->authenticate('first'), $this->eventId));
        self::assertFalse($access->isAvailable($this->authenticate('second'), $this->eventId));
    }

    #[TestDox('Смена или снятие доверенного сопоставления закрывает доступ без повторного входа')]
    public function testMappingRevocationUsesTheSameSession(): void
    {
        $this->actor('current', ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], $this->sourceId);
        $access = new EmployeeFeatureAccess($this->assignments, true);
        self::assertTrue($access->isAvailable($this->authenticate('current'), $this->eventId));

        foreach ([$this->sourceId.'0', null] as $source) {
            $this->db->update('identity_user', ['organizer_source_id' => $source], ['id' => $this->actors['current']['id']]);
            self::assertSame(Decision::Denied, $access->decide($this->authenticate('current'), $this->eventId));
        }
    }

    #[TestDox('Домен email, cookie, query и заголовки клиента не дают служебных полномочий')]
    public function testClientClaimsDoNotGrantAccess(): void
    {
        $this->actor('employee', ['ROLE_ORGANIZER'], $this->sourceId);
        $access = new EmployeeFeatureAccess($this->assignments, true);
        self::assertFalse($access->isAvailable($this->authenticate('employee'), $this->eventId));

        $this->client->setServerParameter('HTTP_X_ROLE', 'ROLE_ADMIN');
        $this->client->setServerParameter('HTTP_X_EMPLOYEE', 'true');
        $this->client->setServerParameter('HTTP_X_ROLES', 'ROLE_ADMIN,ROLE_ORGANIZER,ROLE_EMPLOYEE');
        $this->client->setServerParameter('HTTP_X_ORGANIZER_ID', $this->sourceId);
        $this->client->getCookieJar()->set(new Cookie('ROLE_EMPLOYEE', 'true'));
        $this->client->getCookieJar()->set(new Cookie('employee', 'true'));
        $claims = '?role=ROLE_EMPLOYEE&roles[]=ROLE_ADMIN&employee=true&organizerId='.$this->sourceId.'&EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED=true';
        $user = $this->authenticate('employee', $claims);
        self::assertSame(Decision::Denied, $access->decide($user, $this->eventId));
        self::assertSame(Decision::Unavailable, (new EmployeeFeatureAccess($this->assignments))->decide($user, $this->eventId));

        $this->actor('unassigned', ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], $this->sourceId.'0');
        self::assertSame(Decision::Denied, $access->decide($this->authenticate('unassigned', $claims), $this->eventId));
    }

    private function actor(string $name, array $roles, ?string $source = null): void
    {
        $user = $this->seedUser($name.'-'.$this->eventId.'@example.test');
        $token = bin2hex(random_bytes(32));
        $this->db->update('identity_user', ['roles' => json_encode($roles, JSON_THROW_ON_ERROR), 'organizer_source_id' => $source], ['id' => $user]);
        $this->db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
            VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
        $this->actors[$name] = ['id' => $user, 'token' => $token];
    }

    private function authenticate(string $actor, string $query = ''): Participant
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->actors[$actor]['token']);
        $this->client->request('GET', '/api/v1/auth/session'.$query);
        self::assertResponseIsSuccessful();
        $user = self::getContainer()->get('security.token_storage')->getToken()?->getUser();
        self::assertInstanceOf(Participant::class, $user);

        return $user;
    }

    private function import(int $version, ?string $organizer, bool $stale = false): void
    {
        $snapshot = [
            'sourceId' => $this->eventId, 'sourceVersion' => $version, 'published' => true,
            'startsAt' => '2030-01-01T12:00:00+00:00', 'timezone' => 'Europe/Moscow', 'capacity' => 10,
            'organizerId' => $organizer, 'speakers' => [],
            'translations' => ['ru' => ['title' => 'Событие для проверки сводки', 'description' => '']],
        ];
        $source = new BitrixEventSource(new MockHttpClient(new MockResponse(json_encode(['schemaVersion' => 2, 'items' => [$snapshot]], JSON_THROW_ON_ERROR))), 'https://bitrix.example.test/events', 'test-key');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $result = (new SyncEvents($source, new ImportEvent($em), $em))->sync();
        self::assertSame(0, $result->invalid);
        self::assertSame($stale ? 0 : 1, $result->applied);
        self::assertSame($stale ? 1 : 0, $result->stale);
    }
}
