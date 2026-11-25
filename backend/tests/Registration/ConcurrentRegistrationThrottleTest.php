<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Kernel;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\RegistrationThrottle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

#[TestDox('Конкурентное ограничение частоты регистраций')]
final class ConcurrentRegistrationThrottleTest extends KernelTestCase
{
    private const WORKER = <<<'PHP'
<?php

declare(strict_types=1);

use App\Registration\Exception\RegistrationRejected;
use App\Registration\RegistrationThrottle;
use App\Tests\Registration\ConcurrentRegistrationThrottleKernel;
use Symfony\Component\Dotenv\Dotenv;

$projectDirectory = getenv('EVENTHUB_TEST_PROJECT_DIR');
require $projectDirectory.'/vendor/autoload.php';
require $projectDirectory.'/tests/Registration/ConcurrentRegistrationThrottleTest.php';
(new Dotenv())->bootEnv($projectDirectory.'/.env');

$kernel = new ConcurrentRegistrationThrottleKernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$throttle = $container->get(RegistrationThrottle::class);

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    fwrite(STDERR, "Barrier was not released\n");
    exit(2);
}

try {
    $throttle->assertAllowed($argv[1], $argv[2]);
    fwrite(STDOUT, 'RESULT:'.json_encode(['accepted' => true], JSON_THROW_ON_ERROR)."\n");
} catch (RegistrationRejected $rejection) {
    fwrite(STDOUT, 'RESULT:'.json_encode([
        'accepted' => false,
        'reason' => $rejection->reason,
        'status' => $rejection->statusCode,
        'details' => $rejection->details,
    ], JSON_THROW_ON_ERROR)."\n");
} catch (Throwable $throwable) {
    fwrite(STDERR, $throwable::class.': '.$throwable->getMessage()."\n");
    $kernel->shutdown();
    exit(1);
}

$kernel->shutdown();
PHP;

    private RegistrationThrottle $throttle;
    private string $directory;

    /** @var array{author: array<string, true>, source: array<string, true>} */
    private array $buckets = ['author' => [], 'source' => []];

    protected static function getKernelClass(): string
    {
        return ConcurrentRegistrationThrottleKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->throttle = self::getContainer()->get(RegistrationThrottle::class);
        $this->directory = sys_get_temp_dir().'/eventhub-throttle-'.bin2hex(random_bytes(6));
        if (!mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create the throttle handshake directory.');
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->buckets as $dimension => $keys) {
                $factory = self::getContainer()->get('limiter.registrations_'.$dimension);
                foreach (array_keys($keys) as $key) {
                    $factory->create($key)->reset();
                }
            }
        } finally {
            self::ensureKernelShutdown();
            foreach (glob($this->directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function sharedBuckets(): iterable
    {
        yield 'общий лимит автора' => ['author', 3];
        yield 'общий лимит источника' => ['source', 10];
    }

    #[DataProvider('sharedBuckets')]
    #[TestDox('Последний оставшийся токен получает ровно один конкурентный запрос, а независимый ключ остаётся доступен')]
    public function testLastTokenAllowsExactlyOneConcurrentConsume(string $dimension, int $limit): void
    {
        $run = bin2hex(random_bytes(6));
        $sharedAuthor = 'author-'.$run;
        $sharedSource = 'source-'.$run;

        if ('author' === $dimension) {
            for ($attempt = 1; $attempt < $limit; ++$attempt) {
                $this->consume($sharedAuthor, 'warmup-source-'.$run.'-'.$attempt);
            }
            $authors = [$sharedAuthor, $sharedAuthor];
            $sources = ['source-a-'.$run, 'source-b-'.$run];
            $independent = ['independent-author-'.$run, $sources[0]];
        } else {
            for ($attempt = 1; $attempt < $limit; ++$attempt) {
                $this->consume('warmup-author-'.$run.'-'.$attempt, $sharedSource);
            }
            $authors = ['author-a-'.$run, 'author-b-'.$run];
            $sources = [$sharedSource, $sharedSource];
            $independent = [$authors[0], 'independent-source-'.$run];
        }

        foreach ($authors as $author) {
            $this->buckets['author'][$author] = true;
        }
        foreach ($sources as $source) {
            $this->buckets['source'][$source] = true;
        }

        $outputs = $this->race($dimension, $authors, $sources);
        $results = array_map(
            static fn (string $output): array => json_decode(substr($output, strlen('RESULT:')), true, 512, JSON_THROW_ON_ERROR),
            $outputs,
        );
        $accepted = array_values(array_filter($results, static fn (array $result): bool => $result['accepted']));
        $rejected = array_values(array_filter($results, static fn (array $result): bool => !$result['accepted']));

        self::assertCount(1, $accepted, json_encode($results, JSON_THROW_ON_ERROR));
        self::assertCount(1, $rejected, json_encode($results, JSON_THROW_ON_ERROR));
        self::assertSame('rate_limited', $rejected[0]['reason']);
        self::assertSame(429, $rejected[0]['status']);
        self::assertGreaterThan(0, $rejected[0]['details']['retry_after']);

        $this->consume(...$independent);
    }

    /**
     * @param array{string, string} $authors
     * @param array{string, string} $sources
     * @return array{string, string}
     */
    private function race(string $dimension, array $authors, array $sources): array
    {
        $worker = $this->directory.'/worker.php';
        file_put_contents($worker, self::WORKER, LOCK_EX);
        $processes = [];
        $inputs = [];

        try {
            foreach ($authors as $index => $author) {
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, $worker, $author, $sources[$index]],
                    dirname(__DIR__, 2),
                    [
                        'APP_ENV' => 'test',
                        'APP_DEBUG' => '1',
                        'EVENTHUB_TEST_PROJECT_DIR' => dirname(__DIR__, 2),
                        'EVENTHUB_TEST_THROTTLE_DIMENSION' => $dimension,
                        'EVENTHUB_TEST_THROTTLE_DIRECTORY' => $this->directory,
                    ],
                    $input,
                    20,
                );
                $processes[] = $process;
                $inputs[] = $input;
                $process->start();
            }

            foreach ($processes as $process) {
                self::assertTrue(
                    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')),
                    $process->getOutput().' '.$process->getErrorOutput(),
                );
            }
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }

            $deadline = microtime(true) + 20.0;
            do {
                $running = false;
                foreach ($processes as $process) {
                    if ($process->isRunning()) {
                        $process->checkTimeout();
                        $running = true;
                    }
                }
                if ($running) {
                    usleep(1000);
                }
            } while ($running && microtime(true) < $deadline);
            self::assertFalse($running, 'Concurrent registration workers did not finish within 20 seconds.');

            $outputs = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getOutput().' '.$process->getErrorOutput());
                $result = null;
                foreach (explode("\n", $process->getOutput()) as $line) {
                    if (str_starts_with($line, 'RESULT:')) {
                        $result = $line;
                    }
                }
                self::assertNotNull($result, $process->getOutput().' '.$process->getErrorOutput());
                $outputs[] = $result;
            }

            return $outputs;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
        }
    }

    private function consume(string $author, string $source): void
    {
        $this->buckets['author'][$author] = true;
        $this->buckets['source'][$source] = true;
        $this->throttle->assertAllowed($author, $source);
    }
}

final class ConcurrentRegistrationThrottleKernel extends Kernel
{
    protected function buildContainer(): ContainerBuilder
    {
        $container = parent::buildContainer();
        $container->addCompilerPass(new ConcurrentRegistrationThrottleStoragePass());

        return $container;
    }
}

final class ConcurrentRegistrationThrottleStoragePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (['author', 'source'] as $dimension) {
            $factory = $container->findDefinition('limiter.registrations_'.$dimension);
            $storage = $factory->getArgument(1);
            $decorator = 'test.registration_throttle.storage.'.$dimension;
            $container->register($decorator, ConcurrentRegistrationThrottleStorage::class)
                ->setArguments([$storage, $dimension]);
            $factory->replaceArgument(1, new Reference($decorator));
        }
    }
}

final class ConcurrentRegistrationThrottleStorage implements StorageInterface
{
    private const HANDSHAKE_TIMEOUT = 5.0;

    public function __construct(
        private StorageInterface $storage,
        private string $dimension,
    ) {
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        if (getenv('EVENTHUB_TEST_THROTTLE_DIMENSION') !== $this->dimension) {
            return $this->storage->fetch($limiterStateId);
        }

        $directory = getenv('EVENTHUB_TEST_THROTTLE_DIRECTORY');
        $owner = @fopen($directory.'/owner', 'x');
        if (false !== $owner) {
            try {
                fwrite($owner, (string) getmypid());
            } finally {
                fclose($owner);
            }
            $state = $this->storage->fetch($limiterStateId);
            $this->signal($directory, 'ready');
            $this->waitFor($directory.'/release');

            return $state;
        }
        if (!is_file($directory.'/owner')) {
            throw new \RuntimeException('Unable to elect the throttle storage reader.');
        }

        // A correct lock admits this reader only after the owner resumes; an unlocked reader releases the owner after fetching the same state.
        $this->waitFor($directory.'/ready');
        $state = $this->storage->fetch($limiterStateId);
        $this->signal($directory, 'release');

        return $state;
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->storage->save($limiterState);
    }

    public function delete(string $limiterStateId): void
    {
        $this->storage->delete($limiterStateId);
    }

    private function signal(string $directory, string $name): void
    {
        if (false === file_put_contents($directory.'/'.$name, (string) getmypid(), LOCK_EX)) {
            throw new \RuntimeException('Unable to signal the throttle storage handshake.');
        }
    }

    private function waitFor(string $path): void
    {
        $deadline = microtime(true) + self::HANDSHAKE_TIMEOUT;
        while (!is_file($path) && microtime(true) < $deadline) {
            usleep(1000);
        }
    }
}
