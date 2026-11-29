<?php

declare(strict_types=1);

use App\Kernel;
use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$file = dirname(__DIR__, 2).'/var/acceptance/registration-email-state.json';
$action = $argv[1] ?? '';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

if ('seed' === $action) {
    $assert(!is_file($file), 'A previous acceptance state exists; inspect or clean it explicitly.');
    $fixtures = new class($db) {
        use RegistrationFixtures;

        public function __construct(Connection $db)
        {
            $this->db = $db;
        }

        public function seed(): array
        {
            $id = 'mail-acceptance-'.bin2hex(random_bytes(5));
            $authorEmail = $id.'-author@example.org';
            $author = $this->seedUser($authorEmail);
            $this->seedEvent($id, ['startsAt' => '2030-05-04T12:30:00Z', 'timezone' => 'Asia/Vladivostok']);

            return [$id, $author, $authorEmail];
        }
    };
    [$eventId, $authorId, $authorEmail] = $fixtures->seed();
    $participants = [new SeatParticipant('Alice', $eventId.'-alice@example.org'), new SeatParticipant('Bob', $eventId.'-bob@example.org')];
    $create = $container->get(CreateRegistration::class);
    $first = $create->create($authorId, $authorEmail, $eventId, $participants, 'mail-acceptance');
    $replay = $create->create($authorId, $authorEmail, $eventId, $participants, 'mail-acceptance');
    $assert($first->snapshot() === $replay->snapshot(), 'Replay changed its creation result.');
    $jobs = $db->fetchAllAssociative('SELECT id, recipient_email, payload FROM email_delivery WHERE payload::text LIKE ? ORDER BY id', ['%'.$eventId.'%']);
    $assert(3 === count($jobs), 'A group of two must have exactly three email jobs.');
    $db->executeStatement("UPDATE email_delivery SET available_at = '1900-01-01T00:00:00Z' WHERE payload::text LIKE ?", ['%'.$eventId.'%']);
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    file_put_contents($file, json_encode(compact('eventId', 'authorId', 'authorEmail', 'jobs'), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    echo "SEEDED: two confirmed seats, three durable jobs, timezone Asia/Vladivostok\n";
} else {
    $assert(is_file($file), 'Run seed first.');
    $state = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $eventId = $state['eventId'];
    $jobs = $db->fetchAllAssociative('SELECT id, recipient_email, payload, status, attempts, available_at FROM email_delivery WHERE id IN (?) ORDER BY id',
        [array_column($state['jobs'], 'id')], [Doctrine\DBAL\ArrayParameterType::STRING]);
    $assert(3 === count($jobs), 'A job was lost during deployment.');
    $assert(2 === (int) $db->fetchOne("SELECT count(*) FROM registration WHERE event_id = ? AND status = 'confirmed'", [$eventId]), 'SMTP or deployment changed the confirmed seats.');
    if (in_array($action, ['pending', 'failed-attempt'], true)) {
        foreach ($jobs as $index => $job) {
            $assert('pending' === $job['status'], 'A stopped or incompatible consumer changed a pending job.');
            $assert($state['jobs'][$index]['payload'] === $job['payload'], 'The pending payload was changed or erased.');
        }
        $attempts = array_sum(array_column($jobs, 'attempts'));
        $assert(('pending' === $action ? 0 : 1) === $attempts, 'Unexpected SMTP attempt count.');
        echo strtoupper($action).": payload and seats preserved\n";
    } elseif ('legacy-api' === $action) {
        $http = Symfony\Component\HttpClient\HttpClient::create();
        $ready = $http->request('GET', 'http://eventhub-registration-rollback:8000/ready');
        $assert(200 === $ready->getStatusCode(), 'The old API cannot use the extended database.');
        $event = $http->request('GET', 'http://eventhub-registration-rollback:8000/api/v1/ru/events/'.$eventId);
        $assert(200 === $event->getStatusCode(), 'The old event API failed after the additive schema migration.');
        $assert($eventId === $event->toArray()['event']['sourceId'], 'The old API returned the wrong event.');
        foreach ($jobs as $index => $job) {
            $assert('pending' === $job['status'] && $state['jobs'][$index]['payload'] === $job['payload'], 'Rollback changed pending jobs.');
        }
        echo "LEGACY API: actual Git HEAD serves ready/event; new jobs remain pending with unchanged payload\n";
    } elseif ('wait-retry' === $action) {
        $deadline = microtime(true) + 90;
        do {
            $remaining = (float) $db->fetchOne('SELECT greatest(0, extract(epoch FROM max(available_at) - clock_timestamp())) FROM email_delivery WHERE id IN (?)',
                [array_column($state['jobs'], 'id')], [Doctrine\DBAL\ArrayParameterType::STRING]);
            if ($remaining <= 0) {
                break;
            }
            usleep(200000);
        } while (microtime(true) < $deadline);
        $assert($remaining <= 0, 'The real retry delay did not elapse.');
        echo "RETRY READY: real delay elapsed without editing timestamps\n";
    } elseif ('sent' === $action) {
        $deadline = microtime(true) + 20;
        do {
            $sent = (int) $db->fetchOne("SELECT count(*) FROM email_delivery WHERE id IN (?) AND status = 'sent'",
                [array_column($state['jobs'], 'id')], [Doctrine\DBAL\ArrayParameterType::STRING]);
            if (3 === $sent) {
                break;
            }
            usleep(200000);
        } while (microtime(true) < $deadline);
        $assert(3 === $sent, 'The restarted compatible worker did not deliver all three jobs.');
        $messages = [];
        $offset = 0;
        do {
            $page = json_decode(file_get_contents('http://mailpit:8025/api/v1/messages?limit=100&start='.$offset), true, 512, JSON_THROW_ON_ERROR);
            array_push($messages, ...$page['messages']);
            $offset += count($page['messages']);
        } while ($offset < $page['total'] && [] !== $page['messages']);
        $matched = [];
        foreach ($messages as $message) {
            $recipient = $message['To'][0]['Address'] ?? '';
            if (!in_array($recipient, array_column($state['jobs'], 'recipient_email'), true)) {
                continue;
            }
            $detail = json_decode(file_get_contents('http://mailpit:8025/api/v1/message/'.$message['ID']), true, 512, JSON_THROW_ON_ERROR);
            $assert(str_contains($detail['Text'], '2030-05-04 22:30'), 'Wrong local event date or time in Mailpit.');
            $assert(str_contains($detail['Text'], 'Asia/Vladivostok') && str_contains($detail['Text'], '+10:00'), 'Explicit event timezone is missing.');
            $matched[$recipient] = true;
        }
        $assert(3 === count($matched), 'Mailpit did not receive the participant confirmations and representative summary.');
        echo "SENT: Mailpit recipients, event local time and timezone verified\n";
    } elseif ('cleanup' === $action) {
        $db->executeStatement('DELETE FROM email_delivery WHERE id IN (?)', [array_column($state['jobs'], 'id')], [Doctrine\DBAL\ArrayParameterType::STRING]);
        $db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$eventId]);
        $db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
        $db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
        $db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$state['authorId']]);
        unlink($file);
        echo "CLEANED: only acceptance rows removed\n";
    } else {
        throw new InvalidArgumentException('Unknown acceptance action.');
    }
}
$kernel->shutdown();
