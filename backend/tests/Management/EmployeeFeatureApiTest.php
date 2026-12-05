<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

#[TestDox('Самостоятельная защита сводки при прямом обращении к Symfony')]
final class EmployeeFeatureApiTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private const string FLAG = 'EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED';
    private KernelBrowser $client;
    private string $eventId;
    private string $organizerSourceId;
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
        $this->eventId = 'feature-api-'.bin2hex(random_bytes(8));
        $this->organizerSourceId = $this->eventId.'-organizer';
        $this->seedEvent($this->eventId);
        $this->db->insert('organizer_assignment', [
            'event_id' => $this->eventId,
            'organizer_source_id' => $this->organizerSourceId,
        ]);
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
            unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);
            $_ENV = array_replace($_ENV, $this->originalEnv);
            $_SERVER = array_replace($_SERVER, $this->originalServer);
            putenv(false === $this->originalProcess ? self::FLAG : self::FLAG.'='.$this->originalProcess);
        }
    }

    #[DataProvider('flags')]
    #[TestDox('Нет сессии, неверный, истёкший и отозванный Bearer дают 401 прежде флага и поиска события')]
    public function testAuthenticationPrecedesFlagAndEventLookup(bool $enabled): void
    {
        $this->applyConfiguration($enabled);
        $expired = $this->actor(['ROLE_ADMIN', 'ROLE_EMPLOYEE']);
        $revoked = $this->actor(['ROLE_ADMIN', 'ROLE_EMPLOYEE']);
        $this->db->executeStatement("UPDATE identity_session SET expires_at = clock_timestamp() - interval '1 second' WHERE token_hash = ?", [hash('sha256', $expired)]);
        $this->db->executeStatement('UPDATE identity_session SET revoked_at = clock_timestamp() WHERE token_hash = ?', [hash('sha256', $revoked)]);

        foreach ([null, 'invalid-token', $expired, $revoked] as $token) {
            foreach ([$this->eventId, 'missing-'.$this->eventId] as $eventId) {
                $this->request($token, $eventId);
                $this->assertError(401, 'unauthorized');
            }
        }
    }

    #[TestDox('Выключенный флаг даёт 404 feature_not_available авторизованным пользователям прежде ролей и поиска')]
    public function testDisabledFlagHidesSummary(): void
    {
        $this->applyConfiguration(false);
        foreach ([['ROLE_ADMIN', 'ROLE_EMPLOYEE'], ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], ['ROLE_PARTICIPANT']] as $roles) {
            $token = $this->actor($roles);
            foreach ([$this->eventId, 'missing-'.$this->eventId] as $eventId) {
                $this->request($token, $eventId);
                $this->assertError(404, 'feature_not_available');
            }
        }
    }

    #[DataProvider('eligibility')]
    #[TestDox('Прямой Bearer-запрос требует роль сотрудника и базовое право на событие')]
    public function testEnabledFeatureRequiresEmployeeAndEventAccess(array $roles, string $mapping, bool $allowed): void
    {
        $token = $this->actor($roles, match ($mapping) {
            'assigned' => $this->organizerSourceId,
            'other' => $this->organizerSourceId.'-other',
            default => null,
        });
        $this->request($token);
        if ($allowed) {
            $this->assertSummary();
        } else {
            $this->assertError(403, 'feature_access_denied');
        }
    }

    public static function eligibility(): iterable
    {
        yield 'назначенный организатор-сотрудник' => [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'assigned', true];
        yield 'администратор-сотрудник без назначения' => [['ROLE_ADMIN', 'ROLE_EMPLOYEE'], 'none', true];
        yield 'назначенный организатор без роли сотрудника' => [['ROLE_ORGANIZER'], 'assigned', false];
        yield 'администратор без роли сотрудника' => [['ROLE_ADMIN'], 'none', false];
        yield 'сотрудник с назначением без базовой роли' => [['ROLE_EMPLOYEE'], 'assigned', false];
        yield 'сотрудник без базового права' => [['ROLE_EMPLOYEE'], 'none', false];
        yield 'организатор-сотрудник с чужим назначением' => [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'other', false];
        yield 'организатор-сотрудник без доверенной связи' => [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], 'none', false];
        yield 'участник с назначением без служебных ролей' => [['ROLE_PARTICIPANT'], 'assigned', false];
    }

    #[TestDox('Неизвестное событие даёт event_not_found только после допуска по флагу и ролям')]
    public function testUnknownEventAndDecisionOrder(): void
    {
        foreach ([
            [['ROLE_ADMIN', 'ROLE_EMPLOYEE'], null, 404, 'event_not_found'],
            [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], $this->organizerSourceId, 404, 'event_not_found'],
            [['ROLE_ADMIN'], null, 403, 'feature_access_denied'],
            [['ROLE_EMPLOYEE'], null, 403, 'feature_access_denied'],
        ] as [$roles, $sourceId, $status, $code]) {
            $this->request($this->actor($roles, $sourceId), 'missing-'.$this->eventId);
            $this->assertError($status, $code);
        }
    }

    #[DataProvider('flags')]
    #[TestDox('Query, cookie и заголовки не включают флаг, не добавляют роль и не заменяют назначение')]
    public function testClientClaimsCannotGrantAccess(bool $enabled): void
    {
        $this->applyConfiguration($enabled);
        $claims = '?employee=true&role=ROLE_EMPLOYEE&roles[]=ROLE_ADMIN&organizerId='.$this->organizerSourceId.'&occupancySummaryAvailable=true&EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED=true';
        $this->client->getCookieJar()->set(new Cookie('ROLE_EMPLOYEE', 'true'));
        $this->client->getCookieJar()->set(new Cookie(self::FLAG, 'true'));
        foreach ([
            [['ROLE_ORGANIZER'], $this->organizerSourceId],
            [['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'], null],
        ] as [$roles, $sourceId]) {
            $token = $this->actor($roles, $sourceId);
            $this->client->request('GET', $this->path().$claims, server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_EMPLOYEE' => 'true',
                'HTTP_X_ROLES' => 'ROLE_ADMIN,ROLE_ORGANIZER,ROLE_EMPLOYEE',
                'HTTP_X_ORGANIZER_ID' => $this->organizerSourceId,
                'HTTP_EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED' => 'true',
            ]);
            $this->assertError($enabled ? 403 : 404, $enabled ? 'feature_access_denied' : 'feature_not_available');
        }
    }

    #[TestDox('Публичный каталог игнорирует Bearer, но GET и HEAD сводки всегда проходят защищённый firewall')]
    public function testPublicFirewallCannotBypassSummaryProtection(): void
    {
        $token = $this->actor(['ROLE_ADMIN', 'ROLE_EMPLOYEE']);
        foreach (['GET', 'HEAD'] as $method) {
            foreach (['ru', 'en'] as $locale) {
                $path = '/api/v1/'.$locale.'/events';
                $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer invalid-token']);
                self::assertResponseIsSuccessful();
                $public = self::getContainer()->get(Security::class)->getFirewallConfig(Request::create($path, $method));
                self::assertNotNull($public);
                self::assertFalse($public->isSecurityEnabled());
            }

            $protected = self::getContainer()->get(Security::class)->getFirewallConfig(Request::create($this->path(), $method));
            self::assertNotNull($protected);
            self::assertTrue($protected->isSecurityEnabled());
            self::assertTrue($protected->isStateless());

            foreach ([null, 'invalid-token'] as $bearer) {
                $this->request($bearer, method: $method);
                if ('GET' === $method) {
                    $this->assertError(401, 'unauthorized');
                } else {
                    self::assertResponseStatusCodeSame(401);
                    self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
                    self::assertSame('', $this->client->getResponse()->getContent());
                    $this->assertPrivate();
                }
            }
            $this->request($token, method: $method);
            if ('GET' === $method) {
                $this->assertSummary();
            } else {
                self::assertResponseIsSuccessful();
                self::assertSame('', $this->client->getResponse()->getContent());
                $this->assertPrivate();
            }
            $this->request(null, method: $method);
            self::assertResponseStatusCodeSame(401);
            $this->assertPrivate();
        }
    }

    public static function flags(): iterable
    {
        yield 'флаг включён' => [true];
        yield 'флаг выключен' => [false];
    }

    private function actor(array $roles, ?string $sourceId = null): string
    {
        $user = $this->seedUser($this->eventId.'-'.count($this->actors).'@example.test');
        $token = bin2hex(random_bytes(32));
        $this->db->update('identity_user', [
            'roles' => json_encode($roles, JSON_THROW_ON_ERROR),
            'organizer_source_id' => $sourceId,
        ], ['id' => $user]);
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at)
            VALUES(gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
        $this->actors[] = ['id' => $user];

        return $token;
    }

    private function request(?string $token, ?string $eventId = null, string $method = 'GET'): void
    {
        $this->client->request($method, $this->path($eventId), server: null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    private function path(?string $eventId = null): string
    {
        return '/api/v1/events/'.($eventId ?? $this->eventId).'/occupancy-summary';
    }

    private function assertSummary(): void
    {
        $this->assertJsonResponse($this->client->getResponse(), 200, 'EmployeeOccupancySummary');
        $body = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->eventId, $body['eventId']);
        self::assertSame(['eventId', 'capacity', 'confirmedSeats', 'heldSeats', 'occupiedSeats', 'availableSeats', 'capacityConflict', 'calculatedAt'], array_keys($body));
        $this->assertPrivate();
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        $body = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['error'], array_keys($body));
        self::assertSame($code, $body['error']['code']);
        self::assertSame([], (array) $body['error']['details']);
        if (401 === $status) {
            self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        }
        $this->assertPrivate();
    }

    private function assertPrivate(): void
    {
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('public'));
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
}
