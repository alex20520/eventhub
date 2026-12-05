<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Identity\EmployeeFeatureAccess;
use App\Identity\EmployeeFeatureAccessDecision as Decision;
use App\Identity\Participant;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Серверная конфигурация сводки сотрудников')]
final class EmployeeFeatureConfigurationTest extends KernelTestCase
{
    use RegistrationFixtures;

    private const string FLAG = 'EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED';

    private array $originalEnv;
    private array $originalServer;
    private string|false $originalProcess;
    private string $eventId;
    private string $userId;
    private string $seatId;
    private Participant $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnv = array_intersect_key($_ENV, [self::FLAG => true]);
        $this->originalServer = array_intersect_key($_SERVER, [self::FLAG => true]);
        $this->originalProcess = getenv(self::FLAG);
        $this->applyConfiguration('false');
        $this->db = self::getContainer()->get(Connection::class);
        $this->eventId = 'employee-config-'.bin2hex(random_bytes(8));
        $this->seedEvent($this->eventId);
        $this->userId = $this->seedUser($this->eventId.'@example.test');
        $this->seatId = $this->seedSeat($this->eventId, $this->eventId.'@example.test', $this->userId);
        $this->employee = new Participant($this->userId, $this->eventId.'@example.test', ['ROLE_EMPLOYEE', 'ROLE_ADMIN'], 'same-session', '2030-01-01T00:00:00Z');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db, $this->eventId)) {
                $this->db->delete('registration_group', ['event_id' => $this->eventId]);
                $this->db->delete('event_content', ['source_id' => $this->eventId]);
            }
            if (isset($this->db, $this->userId)) {
                $this->db->delete('identity_user', ['id' => $this->userId]);
            }
        } finally {
            parent::tearDown();
            unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);
            $_ENV = array_replace($_ENV, $this->originalEnv);
            $_SERVER = array_replace($_SERVER, $this->originalServer);
            putenv(false === $this->originalProcess ? self::FLAG : self::FLAG.'='.$this->originalProcess);
        }
    }

    #[DataProvider('disabledConfigurations')]
    #[TestDox('Отсутствующее или выключенное серверное значение закрывает доступ через сервис контейнера')]
    public function testMissingOrDisabledFlag(?string $value): void
    {
        $access = $this->applyConfiguration($value);

        self::assertSame(Decision::Unavailable, $access->decide($this->employee, $this->eventId));
        self::assertFalse($access->isAvailable($this->employee, $this->eventId));
        self::assertSame(Decision::Unauthorized, $access->decide(null, $this->eventId));
    }

    public static function disabledConfigurations(): iterable
    {
        yield 'переменная отсутствует' => [null];
        yield 'строка false' => ['false'];
        yield 'строка 0' => ['0'];
    }

    #[TestDox('Применённое включение и обратное выключение меняют доступ без изменения обычных данных')]
    public function testEnableThenDisableAfterApplyingConfiguration(): void
    {
        $before = $this->db->fetchAssociative('SELECT * FROM registration WHERE id = ?', [$this->seatId]);
        $access = $this->applyConfiguration('false');
        self::assertSame(Decision::Unavailable, $access->decide($this->employee, $this->eventId));

        $enabled = $this->applyConfiguration('true');
        self::assertNotSame($access, $enabled);
        self::assertSame(Decision::Allowed, $enabled->decide($this->employee, $this->eventId));
        self::assertTrue($enabled->isAvailable($this->employee, $this->eventId));
        self::assertSame(Decision::Unauthorized, $enabled->decide(null, $this->eventId));

        $disabled = $this->applyConfiguration('false');
        self::assertNotSame($enabled, $disabled);
        self::assertSame(Decision::Unavailable, $disabled->decide($this->employee, $this->eventId));
        self::assertFalse($disabled->isAvailable($this->employee, $this->eventId));
        self::assertSame($before, self::getContainer()->get(Connection::class)->fetchAssociative('SELECT * FROM registration WHERE id = ?', [$this->seatId]));
    }

    private function applyConfiguration(?string $value): EmployeeFeatureAccess
    {
        self::ensureKernelShutdown();
        if (null === $value) {
            unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);
            putenv(self::FLAG);
        } else {
            $_ENV[self::FLAG] = $_SERVER[self::FLAG] = $value;
            putenv(self::FLAG.'='.$value);
        }
        self::bootKernel();

        return self::getContainer()->get(EmployeeFeatureAccess::class);
    }
}
