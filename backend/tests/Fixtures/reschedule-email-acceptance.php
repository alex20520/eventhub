<?php

declare(strict_types=1);

use App\Kernel;
use App\Notification\DeliverEmail;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$assert('America/Los_Angeles' === date_default_timezone_get(), 'Запустите PHP и API с date.timezone=America/Los_Angeles.');
$assert('America/Los_Angeles' === $db->fetchOne('SHOW timezone'), 'Настройте изолированную БД на America/Los_Angeles.');
$assert(0 === (int) $db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'pending'"), 'Ожидающие задания другого прогона: нужен чистый изолированный стенд.');

$fixtures = new class($db) {
    use RegistrationFixtures;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    public function seed(): array
    {
        $event = 'reschedule-mail-'.bin2hex(random_bytes(5));
        $email = $event.'@example.org';
        $author = $this->seedUser($email);
        $this->seedEvent($event, ['startsAt' => '2030-05-04T12:30:00Z']);
        $group = $this->seedGroup($event, $author);
        $seat = $this->seedSeat($event, $email, $author, ['groupId' => $group]);

        return [$event, $email, $author, $group, $seat];
    }
};
[$event, $email, $author, $group, $seat] = $fixtures->seed();
$token = bin2hex(random_bytes(24));
$db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$author, hash('sha256', $token)]);
$http = HttpClient::create();
$newStart = '2030-05-04T22:15:00Z';
$timezone = 'Asia/Vladivostok';
$import = static function () use ($event, $newStart, $timezone, $assert): void {
    $process = new Process([
        PHP_BINARY, '-d', 'date.timezone=America/Los_Angeles', __DIR__.'/orm-concurrent-import.php',
        $event, 'Перенос через полночь', '2', $newStart, $timezone,
    ], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1'], "GO\n", 15);
    $process->run();
    $assert($process->isSuccessful() && str_contains($process->getOutput(), 'Imported: 1'), 'Реальный импорт не завершился: '.$process->getOutput().$process->getErrorOutput());
};

try {
    $import();
    $job = $db->fetchAssociative('SELECT id, recipient_email FROM email_delivery WHERE deduplication_key LIKE ?', ['event-reschedule:'.$event.':%']);
    $assert(false !== $job && $email === $job['recipient_email'], 'Импорт не сохранил задание участнику.');
    $worker = $container->get(DeliverEmail::class);
    // available_at имеет секундную точность и может округлиться вперёд.
    $deadline = hrtime(true) + 2_000_000_000;
    while (!$worker->deliverNext()) {
        $assert(hrtime(true) < $deadline, 'Worker не взял задание в срок.');
        usleep(50_000);
    }
    $assert('sent' === $db->fetchOne('SELECT status FROM email_delivery WHERE id = ?', [$job['id']]), 'SMTP-доставка не подтверждена.');

    $messages = $http->request('GET', 'http://mailpit:8025/api/v1/messages?limit=100')->toArray()['messages'];
    $matched = array_values(array_filter($messages, static fn (array $message): bool => $email === ($message['To'][0]['Address'] ?? null)));
    $assert(1 === count($matched), 'Mailpit должен содержать одно письмо участнику.');
    $mail = $http->request('GET', 'http://mailpit:8025/api/v1/message/'.$matched[0]['ID'])->toArray();
    $assert('EventHub event rescheduled' === $mail['Subject'], 'Неверная тема письма.');
    $assert(str_contains($mail['Text'], '2030-05-05 08:15') && str_contains($mail['Text'], '+10:00') && str_contains($mail['Text'], $timezone), 'Mailpit: неверная дата, время или отсутствует явный пояс.');
    echo 'MAILPIT '.$matched[0]['ID'].' '.str_replace("\n", ' | ', trim($mail['Text']))."\n";

    foreach (['ru', 'en'] as $locale) {
        $paths = [
            ['/api/v1/'.$locale.'/events/'.$event, 'event'],
            ['/api/v1/'.$locale.'/me/registrations/'.$seat, 'registration'],
            ['/api/v1/'.$locale.'/me/registration-groups/'.$group, 'group'],
            ['/api/v1/'.$locale.'/me/registrations?period=all', 'items'],
        ];
        foreach ($paths as [$path, $key]) {
            $response = $http->request('GET', 'http://api:8000'.$path, ['auth_bearer' => $token]);
            $assert(200 === $response->getStatusCode(), 'API не вернул 200: '.$path);
            $body = $response->toArray();
            if ('items' === $key) {
                $assert(1 === $body['pagination']['totalItems'], 'Список содержит дубли или чужие места.');
                $projection = $body['items'][0]['event'];
            } else {
                $projection = 'event' === $key ? $body[$key] : $body[$key]['event'];
            }
            $assert($timezone === $projection['timezone'], 'API не публикует явный IANA-пояс: '.$path);
            $moment = new DateTimeImmutable($projection['startsAt']);
            $local = $moment->setTimezone(new DateTimeZone($projection['timezone']));
            $assert('2030-05-05 08:15 +10:00' === $local->format('Y-m-d H:i P'), 'API расходится с Mailpit: '.$path);
            $assert($moment->format('U') === (new DateTimeImmutable($newStart))->format('U'), 'API изменил абсолютный момент.');
            if ('event' !== $key) {
                $move = $projection['lastReschedule'];
                $assert('Europe/Moscow' === $move['oldTimezone'] && $timezone === $move['newTimezone'], 'API потерял пояса снимка переноса.');
                $assert($moment->format('U') === (new DateTimeImmutable($move['newStartsAt']))->format('U'), 'Последний перенос расходится с текущим началом.');
                $assert(str_contains($response->getHeaders()['cache-control'][0], 'no-store'), 'Персональное чтение допускает кеширование.');
            }
            echo 'API '.$path.' startsAt='.$projection['startsAt'].' timezone='.$projection['timezone']." MATCH\n";
        }
    }
    $import();
    $assert(1 === (int) $db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$event]), 'Повтор импорта создал перенос.');
    $assert(1 === (int) $db->fetchOne('SELECT count(*) FROM email_delivery WHERE deduplication_key LIKE ?', ['event-reschedule:'.$event.':%']), 'Повтор импорта создал письмо.');
    $assert(!$worker->deliverNext(), 'Повтор импорта оставил новое задание.');
    echo "PASS server PHP/DB=America/Los_Angeles, event=Asia/Vladivostok; real SMTP/Mailpit and eight HTTP GET agree; repeated import has no new delivery.\n";
} finally {
    $db->executeStatement('DELETE FROM email_delivery WHERE deduplication_key LIKE ?', ['event-reschedule:'.$event.':%']);
    $db->executeStatement('DELETE FROM registration_group WHERE id = ?', [$group]);
    $db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$event]);
    $db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$author]);
    $kernel->shutdown();
}
