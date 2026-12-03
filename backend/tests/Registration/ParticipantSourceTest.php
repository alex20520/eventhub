<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\Participant;
use App\Kernel;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\RegistrationRequestListener;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[TestDox('Независимые лимиты адреса и автора за адаптером участника')]
final class ParticipantSourceTest extends KernelTestCase
{
    private RegistrationRequestListener $listener;
    private array $authors = [];
    private array $sources = [];

    protected static function getKernelClass(): string
    {
        return ParticipantSourceKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->listener = self::getContainer()->get(RegistrationRequestListener::class);
    }

    protected function tearDown(): void
    {
        foreach (['author' => $this->authors, 'source' => $this->sources] as $dimension => $keys) {
            foreach (array_unique($keys) as $key) {
                self::getContainer()->get('limiter.registrations_'.$dimension)->create($key)->reset();
            }
        }
        parent::tearDown();
    }

    #[TestDox('Исчерпание одного адреса не блокирует другого посетителя через тот же Next.js')]
    public function testExhaustedSourceDoesNotBlockAnotherVisitor(): void
    {
        $source = '203.0.113.42';
        foreach (range(1, 10) as $_) {
            $this->consumeRequest($this->author(), $source);
        }
        $this->assertRejected($this->author(), $source);
        $this->consumeRequest($this->author(), '198.51.100.42');
    }

    #[TestDox('Смена адреса и ключа операции не сбрасывает лимит автора')]
    public function testAuthorLimitSurvivesAddressChanges(): void
    {
        $author = $this->author();
        foreach (range(1, 3) as $index) {
            $this->consumeRequest($author, '203.0.113.'.$index);
        }
        $this->assertRejected($author, '203.0.113.4');
        $this->consumeRequest($this->author(), '203.0.113.4');
    }

    #[TestDox('Прямой недоверенный клиент не меняет источник подставленным X-Forwarded-For')]
    public function testDirectPeerCannotChooseSource(): void
    {
        foreach (range(1, 10) as $index) {
            $this->consumeRequest($this->author(), '203.0.113.'.$index, '198.51.100.90');
        }
        $this->assertRejected($this->author(), '203.0.113.99', '198.51.100.90');
        $this->consumeRequest($this->author(), '203.0.113.99', '198.51.100.91');
    }

    private function author(): string
    {
        return 'source-test-'.bin2hex(random_bytes(8));
    }

    private function consumeRequest(string $author, string $address, string $peer = '192.0.2.1'): void
    {
        $request = Request::create('/api/v1/registrations', 'POST', server: [
            'REMOTE_ADDR' => $peer,
            'HTTP_X_FORWARDED_FOR' => $address,
            'HTTP_FORWARDED' => 'for=192.0.2.200',
            'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(8)),
        ]);
        $request->attributes->set('_route', 'createRegistrationGroup');
        $source = $request->getClientIp();
        self::assertSame('192.0.2.1' === $peer ? $address : $peer, $source);
        if (!in_array($source, $this->sources, true)) {
            self::getContainer()->get('limiter.registrations_source')->create($source)->reset();
        }
        $this->authors[] = $author;
        $this->sources[] = $source;
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            new Participant($author, 'synthetic@example.test', [], 'synthetic-session', '2099-12-10T12:00:00Z'),
            'api',
            ['ROLE_PARTICIPANT'],
        ));
        $this->listener->throttle(new ControllerEvent(self::$kernel, static fn () => null, $request, HttpKernelInterface::MAIN_REQUEST));
    }

    private function assertRejected(string $author, string $address, string $peer = '192.0.2.1'): void
    {
        try {
            $this->consumeRequest($author, $address, $peer);
            self::fail('Expected rate limit rejection.');
        } catch (RegistrationRejected $rejection) {
            self::assertSame('rate_limited', $rejection->reason);
            self::assertSame(429, $rejection->statusCode);
            self::assertGreaterThan(0, $rejection->details['retry_after']);
        }
    }
}

final class ParticipantSourceKernel extends Kernel
{
    protected function buildContainer(): ContainerBuilder
    {
        $container = parent::buildContainer();
        // Последовательная проверка источников не требует PostgreSQL-блокировок.
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition('registration.rate_limiter.lock_store')
                    ->setClass(InMemoryStore::class)
                    ->setArguments([]);
            }
        });

        return $container;
    }
}
