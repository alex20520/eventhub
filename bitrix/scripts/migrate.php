<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Bitrix\Main\Application;
use EventHub\Migration\HistoryTable;
use EventHub\Migration\MigrationPlan;

$action = $argv[1] ?? 'up';
if (!in_array($action, ['up', 'status'], true)) {
    fwrite(STDERR, "Usage: migrate.php [up|status]\n");
    exit(1);
}
$connection = Application::getConnection();
$locked = false;
$exitCode = 0;
try {
    if ($action === 'up') {
        $lock = $connection->query("SELECT GET_LOCK('eventhub.migrations', 10) AS LOCKED")->fetch();
        if ((int) ($lock['LOCKED'] ?? 0) !== 1) {
            throw new RuntimeException('Another migration process holds the lock');
        }
        $locked = true;
        if (!$connection->isTableExists(HistoryTable::getTableName())) {
            HistoryTable::getEntity()->createDbTable();
        }
    }
    $applied = [];
    if ($connection->isTableExists(HistoryTable::getTableName())) {
        foreach (HistoryTable::getList()->fetchAll() as $row) {
            $applied[$row['VERSION']] = $row['CHECKSUM'];
        }
    }
    $files = glob($_SERVER['DOCUMENT_ROOT'].'/local/migrations/Version*.php');
    if ($files === false) {
        throw new RuntimeException('Cannot list migration files');
    }
    $plan = MigrationPlan::build($applied, $files);
    foreach ($plan as $version => $entry) {
        if (isset($applied[$version])) {
            echo 'Applied: '.$version."\n";
            continue;
        }
        if ($action === 'status') {
            echo 'Pending: '.$version."\n";
            continue;
        }
        $migration = require $entry['path'];
        if (!$migration instanceof Closure) {
            throw new RuntimeException('Migration must return a Closure: '.$version);
        }
        $migration();
        $result = HistoryTable::add(['VERSION' => $version, 'CHECKSUM' => $entry['checksum']]);
        if (!$result->isSuccess()) {
            throw new RuntimeException('Cannot record migration: '.$version);
        }
        echo 'Migrated: '.$version."\n";
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    $exitCode = 1;
} finally {
    if ($locked) {
        $connection->query("SELECT RELEASE_LOCK('eventhub.migrations')")->fetch();
    }
}
exit($exitCode);
