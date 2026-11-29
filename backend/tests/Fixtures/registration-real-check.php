<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$groupId = $argv[1] ?? '';
$eventId = $argv[2] ?? '';
$deliveryStatus = $argv[3] ?? 'pending';

if ($groupId === '' || $eventId === '' || !in_array($deliveryStatus, ['pending', 'sent'], true)) {
    throw new InvalidArgumentException('Usage: registration-real-check.php GROUP_ID EVENT_ID pending|sent');
}

$groupCount = (int) $db->fetchOne(
    'SELECT count(*) FROM registration_group WHERE id = ? AND event_id = ?',
    [$groupId, $eventId],
);
$seatCount = (int) $db->fetchOne(
    "SELECT count(*) FROM registration WHERE group_id = ? AND status = 'confirmed'",
    [$groupId],
);
$jobCount = (int) $db->fetchOne(
    "SELECT count(*) FROM email_delivery
     WHERE deduplication_key = ?
        OR deduplication_key IN (
            SELECT 'registration:' || id::text || ':confirmed' FROM registration WHERE group_id = ?
        )",
    ['registration-group:'.$groupId.':summary', $groupId],
);
$deliveryCount = (int) $db->fetchOne(
    "SELECT count(*) FROM email_delivery
     WHERE status = ? AND (
         deduplication_key = ?
         OR deduplication_key IN (
             SELECT 'registration:' || id::text || ':confirmed' FROM registration WHERE group_id = ?
         )
     )",
    [$deliveryStatus, 'registration-group:'.$groupId.':summary', $groupId],
);
$eventGroupCount = (int) $db->fetchOne(
    'SELECT count(*) FROM registration_group WHERE event_id = ?',
    [$eventId],
);
$eventSeatCount = (int) $db->fetchOne(
    'SELECT count(*) FROM registration WHERE event_id = ?',
    [$eventId],
);
$keyCount = (int) $db->fetchOne(
    'SELECT count(*) FROM registration_request_key WHERE group_id = ?',
    [$groupId],
);

if ($groupCount !== 1 || $seatCount !== 1 || $jobCount !== 2 || $keyCount !== 1
    || $eventGroupCount !== 1 || $eventSeatCount !== 1 || $deliveryCount !== 2) {
    throw new RuntimeException(
        sprintf(
            'Unexpected real registration counts: groups=%d seats=%d jobs=%d keys=%d event_groups=%d event_seats=%d delivery=%d',
            $groupCount,
            $seatCount,
            $jobCount,
            $keyCount,
            $eventGroupCount,
            $eventSeatCount,
            $deliveryCount,
        ),
    );
}

echo "REAL_DB_CHECK groups=1 seats=1 confirmation_jobs=2 request_keys=1 event_groups=1 event_seats=1 {$deliveryStatus}=2\n";
$kernel->shutdown();
