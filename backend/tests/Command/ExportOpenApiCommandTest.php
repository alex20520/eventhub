<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ExportOpenApiCommand;
use Nelmio\ApiDocBundle\Render\RenderOpenApi;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[TestDox('Экспорт OpenAPI из backend')]
final class ExportOpenApiCommandTest extends KernelTestCase
{
    #[TestDox('Повторный экспорт совпадает побайтно, а ручная правка YAML обнаруживается через --check')]
    public function testExportIsRepeatableAndCheckDetectsDrift(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get('nelmio_api_doc.render_docs');
        self::assertInstanceOf(RenderOpenApi::class, $renderer);
        $command = new ExportOpenApiCommand($renderer);
        $tester = new CommandTester($command);
        $path = tempnam(sys_get_temp_dir(), 'eventhub-openapi-test-');
        self::assertNotFalse($path);

        try {
            self::assertSame(Command::SUCCESS, $tester->execute(['--output' => $path]));
            $first = file_get_contents($path);
            self::assertNotFalse($first);
            self::assertSame(Command::SUCCESS, $tester->execute(['--output' => $path]));
            self::assertSame($first, file_get_contents($path));
            self::assertSame(Command::SUCCESS, $tester->execute(['--output' => $path, '--check' => true]));

            self::assertNotFalse(file_put_contents($path, $first."\n# intentional drift\n"));
            self::assertSame(Command::FAILURE, $tester->execute(['--output' => $path, '--check' => true]));
            self::assertStringContainsString('stale', $tester->getDisplay());
        } finally {
            unlink($path);
        }
    }
}
