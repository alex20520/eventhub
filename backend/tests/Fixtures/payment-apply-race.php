<?php

declare(strict_types=1);

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(Connection::class);
if (false !== ($applicationName = getenv('PAYMENT_RACE_NAME'))) {
    $connection->fetchOne("SELECT set_config('application_name', ?, false)", [$applicationName]);
}

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    fwrite(STDERR, "Barrier was not released\n");
    exit(2);
}

$application = new Application($kernel);
$tester = new CommandTester($application->find('app:payment:apply'));
$exitCode = $tester->execute(['--once' => true, '--limit' => 10]);
fwrite(STDOUT, 'OK:'.$exitCode."\n".$tester->getDisplay());
$kernel->shutdown();
exit(0);
