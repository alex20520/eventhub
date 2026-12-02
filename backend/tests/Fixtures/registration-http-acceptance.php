<?php

declare(strict_types=1);

// В том числе при отказе проверки аргументы стека не должны раскрывать Bearer.
ini_set('zend.exception_ignore_args', '1');

use App\Kernel;
use App\Notification\DeliverEmail;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
// Прогон требует пустой отдельной БД: фоновые потребители здесь не запускаются.
foreach (['identity_user', 'registration', 'event_content', 'email_delivery'] as $table) {
    $assert(0 === (int) $db->fetchOne('SELECT count(*) FROM '.$table), 'Нужен чистый изолированный стенд: '.$table);
}
$http = HttpClient::create(['max_redirects' => 0, 'timeout' => 10]);
$requests = 0;
$statuses = [];
$request = static function (string $method, string $path, int $status, ?string $token = null, array $options = [], ?string $error = null, bool $personal = true) use ($http, $assert, &$requests, &$statuses): array {
    if (null !== $token) {
        $options['auth_bearer'] = $token;
    }
    $response = $http->request($method, 'http://api:8000'.$path, $options);
    $actual = $response->getStatusCode();
    ++$requests;
    $statuses[$actual] = ($statuses[$actual] ?? 0) + 1;
    $assert($status === $actual, $method.' '.$path.': expected '.$status.', got '.$actual);
    $headers = $response->getHeaders(false);
    $assert(!isset($headers['location']), 'Неожиданный redirect: '.$path);
    if ($personal) {
        $assert(str_contains($headers['cache-control'][0] ?? '', 'no-store'), 'Нет no-store: '.$path);
    }
    $raw = $response->getContent(false);
    if (!$personal || 204 === $status || 202 === $status) {
        return [];
    }
    $assert(str_contains($headers['content-type'][0] ?? '', 'application/json'), 'Не JSON: '.$path);
    $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (null !== $error) {
        $assert($error === ($body['error']['code'] ?? null), 'Неверный код ошибки: '.$path);
        $assert(is_string($body['error']['message'] ?? null) && is_string($body['error']['requestId'] ?? null), 'Нет ErrorResponse: '.$path);
        $assert(is_object(json_decode($raw)->error->details), 'details должен быть объектом: '.$path);
        if (401 === $status) {
            $assert('Bearer' === ($headers['www-authenticate'][0] ?? null), 'Нет Bearer challenge: '.$path);
        }
    }

    return $body;
};
$worker = $container->get(DeliverEmail::class);
$deliver = static function () use ($db, $worker, $assert): void {
    $deadline = hrtime(true) + 10_000_000_000;
    while (0 < (int) $db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'pending'")) {
        $assert(hrtime(true) < $deadline, 'Не завершилась SMTP-доставка.');
        if (!$worker->deliverNext()) {
            usleep(50_000);
        }
    }
    $assert(0 === (int) $db->fetchOne("SELECT count(*) FROM email_delivery WHERE status <> 'sent'"), 'Есть недоставленные письма.');
};
$messages = static function (string $email, string $subject) use ($http): array {
    $page = $http->request('GET', 'http://mailpit:8025/api/v1/messages?limit=100')->toArray();
    $matched = [];
    foreach ($page['messages'] as $message) {
        if ($email === ($message['To'][0]['Address'] ?? null) && $subject === $message['Subject']) {
            $matched[] = $http->request('GET', 'http://mailpit:8025/api/v1/message/'.$message['ID'])->toArray();
        }
    }

    return $matched;
};
$tokens = [];
$login = static function (string $email) use ($request, $deliver, $messages, $assert, &$tokens): string {
    $request('POST', '/api/v1/auth/email-codes', 202, options: ['json' => ['email' => $email]], personal: false);
    $deliver();
    $mail = $messages($email, 'EventHub login code');
    $assert(1 === count($mail) && 1 === preg_match('/code is: ([0-9]{6})/', $mail[0]['Text'], $match), 'Нет реального кода в Mailpit.');
    $body = $request('POST', '/api/v1/auth/sessions', 201, options: ['json' => ['email' => $email, 'code' => $match[1]]]);
    $tokens[] = $body['token'];

    return $body['token'];
};
$fixture = new class($db) {
    use RegistrationFixtures;

    public function __construct(Connection $db) { $this->db = $db; }

    public function prepare(string $id, string $adminEmail, string $outsiderEmail): array
    {
        $admin = $this->seedUser($adminEmail);
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', ['["ROLE_ADMIN"]', $admin]);
        $outsider = $this->seedUser($outsiderEmail);
        $this->seedEvent($id, ['capacity' => 3]);
        $this->db->executeStatement("INSERT INTO event_translation(event_id, locale, title, description) VALUES (?, 'en', 'Acceptance meetup', '')", [$id]);
        $this->seedEvent($id.'-foreign');
        $foreign = $this->seedSeat($id.'-foreign', $outsiderEmail, $outsider);
        $this->seedEvent($id.'-closed', ['startsAt' => (new DateTimeImmutable('+5 minutes'))->format(DATE_ATOM)]);
        $closed = $this->seedSeat($id.'-closed', $outsiderEmail, $outsider);
        $expired = $this->seedSeat($id.'-foreign', $adminEmail, $outsider, [
            'status' => 'pending_payment', 'holdCreatedAt' => (new DateTimeImmutable('-2 hours'))->format(DATE_ATOM),
            'holdExpiresAt' => (new DateTimeImmutable('-1 hour'))->format(DATE_ATOM),
        ]);

        return [$admin, $foreign, $closed, $expired];
    }
};
$id = 'http-51-'.bin2hex(random_bytes(5));
$email = static fn (string $role): string => $id.'-'.$role.'@example.org';
$cancelPath = static fn (string $seat): string => '/api/v1/registrations/'.$seat.'/cancellation';
$listPath = '/api/v1/ru/me/registrations?period=all';
$create = static fn (string $name, string $email): array => ['eventId' => $id, 'participants' => [['name' => $name, 'email' => $email]]];
$available = static function (int $expected) use ($request, $id, $assert): void {
    $body = $request('GET', '/api/v1/ru/events/'.$id, 200, personal: true);
    $assert($expected === $body['event']['availability']['availableSeats'], 'Неверная свободная вместимость.');
};

try {
    [$adminId, $foreign, $closed, $expired] = $fixture->prepare($id, $email('admin'), $email('outsider'));
    $rep = $login($email('rep'));
    $assert(false === $db->fetchOne('SELECT id FROM identity_user WHERE normalized_email = ?', [$email('colleague')]), 'У коллеги уже есть аккаунт.');
    $created = $request('POST', '/api/v1/registrations', 201, $rep, ['json' => ['eventId' => $id, 'participants' => [
        ['name' => 'Коллега', 'email' => strtoupper($email('colleague'))],
        ['name' => 'Сосед', 'email' => $email('sibling')],
        ['name' => 'Администратор', 'email' => $email('admin')],
    ]], 'headers' => ['Idempotency-Key' => 'create-51']]);
    [$seat, $sibling, $adminSeat] = array_column($created['seats'], 'registrationId');
    $group = $created['groupId'];
    $assert(null === $db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seat]), 'Место до входа должно иметь participant_id=null.');
    $colleague = $login($email('colleague'));
    $admin = $login($email('admin'));
    $colleagueId = $db->fetchOne('SELECT id FROM identity_user WHERE normalized_email = ?', [$email('colleague')]);
    $assert(null === $db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seat]), 'Вход не должен требовать перепривязки места.');
    echo "PASS first login after HTTP creation: real email code, SMTP/Mailpit, participant_id=null\n";

    foreach ([[$colleague, [$seat]], [$rep, [$seat, $sibling, $adminSeat]], [$admin, [$adminSeat, $expired]]] as [$token, $expected]) {
        $items = $request('GET', $listPath, 200, $token);
        $actual = array_column($items['items'], 'registrationId');
        sort($actual);
        sort($expected);
        $assert($actual === $expected && count($expected) === $items['pagination']['totalItems'], 'Список содержит чужие места или дубли.');
    }
    foreach ([$colleague, $admin] as $token) {
        $own = $token === $colleague ? $seat : $adminSeat;
        $body = $request('GET', '/api/v1/ru/me/registrations/'.$own, 200, $token)['registration'];
        $assert(false === $body['isGroupAuthor'] && null === $body['actions']['pay'] && null === $body['payment'] && null === $body['refund'], 'Личная проекция раскрыла группу/чужие финансы.');
        $raw = json_encode($body, JSON_THROW_ON_ERROR);
        foreach ([$email('rep'), $email('sibling'), $foreign, 'Сосед', 'gateway', 'token', 'checkout'] as $hidden) {
            $assert(!str_contains($raw, $hidden), 'Личная проекция раскрыла чужие данные.');
        }
        $request('GET', '/api/v1/ru/me/registration-groups/'.$group, 404, $token, error: 'registration_group_not_found');
        $request('GET', '/api/v1/ru/me/registrations/'.$sibling, 404, $token, error: 'registration_not_found');
    }
    $request('POST', $cancelPath($sibling), 404, $colleague, error: 'registration_not_found');
    foreach (['00000000-0000-0000-0000-000000000000', 'bad-id', $foreign] as $hidden) {
        $request('GET', '/api/v1/ru/me/registrations/'.$hidden, 404, $colleague, error: 'registration_not_found');
        $request('GET', '/api/v1/ru/me/registration-groups/'.$hidden, 404, $colleague, error: 'registration_group_not_found');
        $request('POST', $cancelPath($hidden), 404, $colleague, error: 'registration_not_found');
    }
    echo "PASS privacy: colleague/administrator personal scope, representative sees all 3; foreign/unknown/malformed IDs=404\n";

    $tails = ['registrations', 'registrations/'.$seat, 'registration-groups/'.$group];
    foreach (['ru' => 'Митап', 'en' => 'Acceptance meetup'] as $locale => $title) {
        foreach ($tails as $tail) {
            $path = '/api/v1/'.$locale.'/me/'.$tail;
            foreach ([null, 'invalid-session'] as $token) {
                $request('GET', $path, 401, $token, error: 'unauthorized');
            }
            foreach (['', '?locale=ru', '?locale=en', '?locale=', '?locale=de', '?locale%5B%5D=en'] as $query) {
                $body = $request('GET', $path.$query, 200, $rep);
                $view = $body['items'][0] ?? $body['registration'] ?? $body['group'];
                $assert($title === $view['event']['title'] && true === $view['isGroupAuthor'], 'Query locale изменил язык пути/авторство.');
                $assert(null === $view['event']['lastReschedule'], 'Выдуман перенос.');
            }
        }
    }
    foreach (['/api/v1/me/', '/api/v1//me/', '/api/v1/de/me/'] as $prefix) {
        foreach ($tails as $tail) {
            foreach ([null, 'invalid-session', $rep] as $token) {
                // Router 404 не обещает формат тела и no-store; invalid Bearer доказывает порядок до Security.
                $request('GET', $prefix.$tail, 404, $token, personal: false);
            }
        }
    }
    foreach ([null, 'invalid-session'] as $token) {
        $request('POST', $cancelPath($seat), 401, $token, error: 'unauthorized');
    }
    echo "PASS locale: 36 localized GET, 12 GET unauthorized; 27 router 404 before authentication, no redirects\n";

    foreach (['?page=0', '?page_size%5B%5D=1', '?period=invalid'] as $query) {
        $request('GET', '/api/v1/ru/me/registrations'.$query, 422, $colleague, error: 'invalid_registration_query');
    }
    $request('POST', $cancelPath($seat), 422, $colleague, ['json' => ['actorId' => $adminId, 'amountMinor' => 100, 'cancelledAt' => '2030-01-01']], 'invalid_cancellation_request');
    $request('POST', $cancelPath($seat), 422, $colleague, ['headers' => ['Idempotency-Key' => str_repeat('x', 201)]], 'invalid_cancellation_request');
    $request('POST', $cancelPath($closed), 409, $admin, error: 'cancellation_closed');
    $request('POST', $cancelPath($expired), 409, $admin, error: 'registration_not_cancellable');
    $assert(0 === (int) $db->fetchOne('SELECT count(*) FROM registration_cancellation'), 'Отказ сохранил отмену.');
    $available(0);
    $request('POST', '/api/v1/registrations', 409, $rep, ['json' => $create('Повтор', $email('colleague'))], 'no_seats');
    echo "PASS refusals: 401/404/409/422; invalid body/key/query, admin cutoff and expired hold; no cancellations\n";

    $first = $request('POST', $cancelPath($seat), 200, $colleague, ['headers' => ['Idempotency-Key' => 'cancel-51']]);
    $assert($colleagueId === $first['cancellation']['actorId'] && 'cancelled' === $first['cancellation']['status'], 'Неверный исполнитель/статус.');
    $assert(1 === preg_match('/\.\d{6}[+-]00:00$/', $first['cancellation']['cancelledAt']), 'Нет микросекунд UTC.');
    $assert('not_required' === $first['financial']['status'] && 'free_seat' === $first['financial']['reason'] && [] === $first['refunds'], 'Неверные финансы бесплатного места.');
    foreach ([[$colleague, 'cancel-51'], [$colleague, 'other-key'], [$rep, null], [$admin, null]] as [$token, $key]) {
        $repeat = $request('POST', $cancelPath($seat), 200, $token, null === $key ? [] : ['headers' => ['Idempotency-Key' => $key]]);
        $assert($first === $repeat, 'Повтор изменил принятое решение.');
    }
    foreach (['ru', 'en'] as $locale) {
        $view = $request('GET', '/api/v1/'.$locale.'/me/registrations/'.$seat, 200, $colleague)['registration'];
        $assert($first['cancellation'] === $view['cancellation'] && $first['financial'] === $view['financial'] && 'cancelled' === $view['status'], 'Чтение расходится с отменой.');
        $assert(false === $view['actions']['cancel']['allowed'] && null === $view['actions']['pay'], 'Отменённое место предлагает действие.');
        $items = $request('GET', '/api/v1/'.$locale.'/me/registrations?period=all', 200, $colleague)['items'];
        $assert(1 === count($items) && $first['cancellation'] === $items[0]['cancellation'], 'Список потерял отменённое место.');
        $seats = $request('GET', '/api/v1/'.$locale.'/me/registration-groups/'.$group, 200, $rep)['group']['seats'];
        $byId = array_column($seats, null, 'registrationId');
        $assert('cancelled' === $byId[$seat]['status'] && 'confirmed' === $byId[$sibling]['status'] && 'confirmed' === $byId[$adminSeat]['status'], 'Отмена затронула соседей.');
    }
    $assert(1 === (int) $db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$seat]), 'Повтор создал снимок.');
    $assert(1 === (int) $db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$seat]), 'Повтор создал историю.');
    $available(1);
    $request('POST', '/api/v1/registrations', 409, $colleague, ['json' => $create('Сосед повторно', $email('sibling'))], 'already_registered');
    $replacement = $request('POST', '/api/v1/registrations', 201, $rep, ['json' => $create('Новая запись', $email('colleague'))]);
    $assert($replacement['seats'][0]['registrationId'] !== $seat && 'confirmed' === $replacement['seats'][0]['status'], 'Email/место не освобождены.');
    $request('POST', $cancelPath($seat), 200, $colleague);
    $available(0);
    echo "PASS colleague cancellation/replays/readback; one snapshot/history; capacity 0->1->0 and same email rebooked over HTTP\n";

    $repCancel = $request('POST', $cancelPath($sibling), 200, $rep, ['headers' => ['Idempotency-Key' => 'rep-key']]);
    $repId = $db->fetchOne('SELECT id FROM identity_user WHERE normalized_email = ?', [$email('rep')]);
    $assert($repId === $repCancel['cancellation']['actorId'], 'Отменяет не представитель.');
    $repView = $request('GET', '/api/v1/en/me/registrations/'.$sibling, 200, $rep)['registration'];
    $assert($repCancel['cancellation'] === $repView['cancellation'], 'Чтение представителя потеряло отмену.');
    $request('POST', $cancelPath($adminSeat), 409, $rep, ['headers' => ['Idempotency-Key' => 'rep-key']], 'idempotency_key_conflict');
    $assert('confirmed' === $db->fetchOne('SELECT status FROM registration WHERE id = ?', [$adminSeat]), 'Конфликт отменил другое место.');
    $adminCancel = $request('POST', $cancelPath($foreign), 200, $admin);
    $assert($adminId === $adminCancel['cancellation']['actorId'], 'Нет административного права отмены чужого места.');
    $assert($adminCancel === $request('POST', $cancelPath($foreign), 200, $admin), 'Повтор администратора изменил отмену.');
    $request('GET', '/api/v1/ru/me/registrations/'.$foreign, 404, $admin, error: 'registration_not_found');
    $available(1);
    echo "PASS representative cancellation/key conflict; administrator cancels foreign seat while /me stays private\n";

    $deliver();
    foreach (['colleague', 'sibling', 'admin'] as $role) {
        $mail = $messages($email($role), 'EventHub registration confirmed');
        $assert(('colleague' === $role ? 2 : 1) === count($mail), 'Неверное число подтверждений SMTP.');
        foreach ($mail as $message) {
            $assert(str_contains($message['Text'], 'Europe/Moscow') && !str_contains($message['Text'], $email('rep')) && !str_contains($message['Text'], 'Сосед, '), 'Письмо участника раскрыло чужое или потеряло пояс.');
        }
    }
    $assert(2 === count($messages($email('rep'), 'EventHub group confirmation')), 'Нет сводок представителю.');
    $assert(9 === (int) $db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'sent' AND payload::jsonb = '{}'::jsonb"), 'Доставка не очистила payload.');
    echo "PASS Mailpit: 3 login codes, 4 personal confirmations, 2 representative summaries; payloads cleared\n";
    ksort($statuses);
    echo 'PASS HTTP requests='.$requests.' statuses='.json_encode($statuses, JSON_THROW_ON_ERROR)."; no Next.js, no gateway calls\n";
} finally {
    foreach ($tokens as $token) {
        $request('DELETE', '/api/v1/auth/session', 204, $token, personal: false);
    }
    $db->executeStatement('DELETE FROM email_delivery WHERE recipient_email LIKE ?', [$id.'-%@example.org']);
    $db->executeStatement('DELETE FROM registration_group WHERE event_id LIKE ?', [$id.'%']);
    $db->executeStatement('DELETE FROM event_content WHERE source_id LIKE ?', [$id.'%']);
    $db->executeStatement('DELETE FROM email_verification_request WHERE normalized_email LIKE ?', [$id.'-%@example.org']);
    $db->executeStatement('DELETE FROM identity_user WHERE normalized_email LIKE ?', [$id.'-%@example.org']);
    $kernel->shutdown();
    echo "CLEANED acceptance rows and sessions; synthetic mail remains until isolated stand removal\n";
}
