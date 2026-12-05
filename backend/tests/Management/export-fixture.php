<?php

declare(strict_types=1);

use App\Kernel;
use App\Tests\Management\ParticipantExportFixture;
use Doctrine\DBAL\Connection;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[$script, $operation, $event] = $argv;
if (!preg_match('/^csv-browser-[0-9a-f-]{36}$/D', $event)) {
    throw new InvalidArgumentException('Неверный ID тестового события');
}
$kernel = new Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
$fixture = new ParticipantExportFixture($db);
switch ($operation) {
    case 'seed':
        echo json_encode($fixture->seed($event), JSON_THROW_ON_ERROR);
        break;
    case 'audit':
        echo json_encode($db->fetchAllAssociative('SELECT id,actor_id,state,row_count,byte_count FROM export_audit WHERE event_id=?', [$event]), JSON_THROW_ON_ERROR);
        break;
    case 'clean':
        $fixture->cleanup($event);
        break;
    default:
        throw new InvalidArgumentException('Неизвестная операция');
}
