<?php

declare(strict_types=1);

require dirname(__DIR__).'/local/modules/eventhub/lib/Migration/MigrationPlan.php';

use EventHub\Migration\MigrationPlan;

$directory = sys_get_temp_dir().'/eventhub-migration-test-'.bin2hex(random_bytes(6));
mkdir($directory);
$version = 'Version20261113000100';
$file = $directory.'/'.$version.'.php';
$source = '<?php return static function (): void {};';
$checks = 0;

function expectFailure(array $applied, array $files, string $message): void
{
    global $checks;
    try {
        MigrationPlan::build($applied, $files);
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), $message)) {
            throw new RuntimeException('Unexpected error: '.$exception->getMessage());
        }
        ++$checks;
        return;
    }
    throw new RuntimeException('Expected migration integrity error: '.$message);
}

try {
    file_put_contents($file, $source);
    $checksum = hash_file('sha256', $file);
    $applied = [$version => $checksum];
    if (MigrationPlan::build($applied, [$file])[$version]['checksum'] !== $checksum) {
        throw new RuntimeException('Unchanged applied migration rejected');
    }
    ++$checks;

    // Missing migration must fail even when other pending files are valid.
    $pending = $directory.'/Version20261113000000.php';
    file_put_contents($pending, '<?php throw new RuntimeException("Must not execute during planning");');
    expectFailure($applied, [$pending], 'Applied migration is missing');
    expectFailure($applied, [], 'Applied migration is missing');

    $renamed = $directory.'/Version20261114000100.php';
    rename($file, $renamed);
    expectFailure($applied, [$renamed], 'Applied migration is missing');
    rename($renamed, $file);

    file_put_contents($file, $source.' // changed');
    expectFailure($applied, [$pending, $file], 'Applied migration was modified');
    file_put_contents($file, $source);

    $plan = MigrationPlan::build($applied, [$file, $pending]);
    if (array_keys($plan) !== ['Version20261113000000', $version]) {
        throw new RuntimeException('Migrations are not ordered');
    }
    ++$checks;
    echo 'PASS: '.$checks." migration history checks\n";
} finally {
    foreach (glob($directory.'/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}
