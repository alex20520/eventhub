<?php

declare(strict_types=1);

/**
 * Organizer acceptance through the standard Bitrix web admin (HTTP forms).
 *
 * The CLI call of CIBlockElement::Update does not prove that the organizer can
 * actually reach and use the admin UI, so this script drives the real pages:
 * login form, element edit form, two separate saves. Every action is verified
 * against the protected export (the exact payload Symfony imports).
 *
 * Permission model of this build, verified not assumed:
 *  - The admin folder is gated by the file permission task, not by a group
 *    flag: the main prolog calls
 *      $USER->CanDoFileOperation('fm_view_file', [SITE_ID, $scriptFile])
 *    which walks /bitrix/.access.php through CMain::GetFileAccessPermission().
 *    The distribution ships $PERM["admin"]["*"]="D", and only group 1 bypasses
 *    that walk (hardcoded $bAdminM branch).
 *  - Version20261121000400 adds $PERM["admin"]["<organizer group>"]="R"
 *    (main file task R = fm_view_file/fm_view_listing) and revokes the
 *    organizers' group 1 membership, so no administrator rights are involved.
 *  - The editorial action itself is governed by the infoblock rights:
 *    group 5 keeps W on the three EventHub infoblocks.
 *
 * Modes (all idempotent, run inside the bitrix container):
 *   php ui-admin-check.php access            permission matrix with negative controls
 *   php ui-admin-check.php login             organizer logs in via the form
 *   php ui-admin-check.php save-capacity <N> separate save: change capacity
 *   php ui-admin-check.php unpublish         separate save: unpublish
 *   php ui-admin-check.php restore           back to seed state (100, active)
 *   php ui-admin-check.php show              machine-readable current state
 */

$mode = $argv[1] ?? '';
$modes = ['access', 'login', 'save-capacity', 'unpublish', 'restore', 'show'];
if (!in_array($mode, $modes, true)) {
    fwrite(STDERR, "usage: ui-admin-check.php <access|login|save-capacity N|unpublish|restore|show>\n");
    exit(2);
}

require '/opt/eventhub/bootstrap.php';

const BASE = 'http://127.0.0.1';
const ORGANIZER_GROUP_NAME = 'EventHub organizers';
const ADMIN_FOLDER = '/bitrix/admin';

$connection = \Bitrix\Main\Application::getConnection();
$secret = getenv('BITRIX_API_SECRET');
if (!$secret) {
    throw new RuntimeException('BITRIX_API_SECRET is not set');
}

/** Jar per identity so one session cannot mask another identity's rights. */
function jarFor(string $login): string
{
    return '/tmp/bx-ui-jar-'.preg_replace('/[^a-z0-9_]/i', '', $login).'.txt';
}

/** Run curl with an argument list; returns [exitCode, body-or-w-output]. */
function curl(array $args): array
{
    $cmd = array_merge(['curl', '-s'], array_map('escapeshellarg', $args));
    exec(implode(' ', $cmd).' 2>&1', $out, $rc);

    return [$rc, implode("\n", $out)];
}

/** GET a page with a session jar; returns [httpCode, body]. */
function httpGet(string $url, string $jar): array
{
    [$rc, $body] = curl(['-b', $jar, '-c', $jar, '-o', '/tmp/ui-page.html', '-w', '%{http_code}', $url]);
    if ($rc !== 0) {
        throw new RuntimeException("GET {$url} failed: {$body}");
    }

    return [$body, (string) @file_get_contents('/tmp/ui-page.html')];
}

/**
 * The admin prolog answers a denied request with the auth form; in admin
 * context that is the machine readable payload
 * {"TYPE":"ERROR","MESSAGE":"Доступ запрещен."}. The translation dictionary of
 * every panel page also contains the phrase "Доступ запрещен", so the JSON
 * marker is the reliable signal.
 */
function isAccessDenied(string $html): bool
{
    return str_contains($html, 'adminLogin.setAuthResult') && str_contains($html, '"TYPE":"ERROR"');
}

/** True when the page is the login form instead of the requested screen. */
function isLoginForm(string $html): bool
{
    return substr_count($html, 'USER_LOGIN') >= 2 && !str_contains($html, 'form_element_1_form');
}

function loginPageSessid(string $jar): string
{
    [, $page] = httpGet(BASE.'/bitrix/admin/login.php', $jar);
    if (!preg_match('/<input[^>]*id="sessid"[^>]*value="([^"]+)"/', $page, $m)
        && !preg_match('/<input[^>]*value="([^"]+)"[^>]*id="sessid"/', $page, $m)) {
        throw new RuntimeException('sessid hidden field not found on the login page');
    }

    return $m[1];
}

function doLogin(string $login, string $password): void
{
    $jar = jarFor($login);
    @unlink($jar);
    $sessid = loginPageSessid($jar);
    $args = [
        '-b', $jar, '-c', $jar, '-o', '/tmp/ui-login.html', '-w', '%{http_code}',
        '--data-urlencode', 'AUTH_FORM=Y',
        '--data-urlencode', 'TYPE=AUTH',
        '--data-urlencode', "USER_LOGIN={$login}",
        '--data-urlencode', "USER_PASSWORD={$password}",
        '--data-urlencode', "sessid={$sessid}",
        '--data-urlencode', 'Login=1',
        BASE.'/bitrix/admin/login.php',
    ];
    [$rc, $code] = curl($args);
    if ($rc !== 0 || $code !== '200') {
        throw new RuntimeException("login POST failed (http {$code})");
    }
}

/** True when this identity opens the admin panel. */
function hasPanelAccess(string $jar): bool
{
    [$code, $page] = httpGet(BASE.'/bitrix/admin/index.php', $jar);

    // "Выход" is the logout item of a rendered panel; denial renders neither.
    return $code === '200' && str_contains($page, 'Выход') && !isAccessDenied($page);
}

function ensureOrganizerSession(): string
{
    $login = getenv('BITRIX_ORGANIZER_LOGIN') ?: 'organizer';
    $jar = jarFor($login);
    if (hasPanelAccess($jar)) {
        return $jar;
    }
    $password = getenv('BITRIX_ORGANIZER_PASSWORD') ?: 'EventHub-organizer-2026!';
    doLogin($login, $password);
    if (!hasPanelAccess($jar)) {
        throw new RuntimeException("organizer {$login} cannot open the admin panel");
    }

    return $jar;
}

function exportItem(int $elementId): array
{
    global $secret;
    [$rc, $body] = curl([
        '-H', "X-INTEGRATION-Secret: {$secret}",
        BASE."/local/api/events.php?id={$elementId}",
    ]);
    if ($rc !== 0) {
        throw new RuntimeException("export GET failed for element {$elementId}");
    }
    $data = json_decode($body, true);
    if (!is_array($data) || !isset($data['items'][0])) {
        throw new RuntimeException("export returned no item for element {$elementId}");
    }

    return $data['items'][0];
}

function demoElement(): array
{
    global $connection;
    // The element title lives in the TITLE property, not in b_iblock_element;
    // the stable seed code is the reliable lookup key.
    $el = $connection->query(
        "SELECT e.ID FROM b_iblock_element e"
        ." JOIN b_iblock b ON b.ID = e.IBLOCK_ID"
        ." WHERE b.CODE = 'events' AND e.CODE = 'frontend-meetup' LIMIT 1",
    )->fetch();
    if (!$el) {
        throw new RuntimeException('demo event (Frontend Meetup) not found');
    }
    $prop = $connection->query(
        "SELECT p.ID FROM b_iblock_property p"
        ." JOIN b_iblock b ON b.ID = p.IBLOCK_ID"
        ." WHERE b.CODE = 'events' AND p.CODE = 'CAPACITY' LIMIT 1",
    )->fetch();
    if (!$prop) {
        throw new RuntimeException('CAPACITY property not found');
    }

    return ['element' => (int) $el['ID'], 'capacityProp' => (int) $prop['ID']];
}

function organizerGroupId(): int
{
    $group = CGroup::GetList('c_sort', 'asc', ['NAME' => ORGANIZER_GROUP_NAME])->Fetch();
    if (!$group) {
        throw new RuntimeException('organizer group is missing');
    }

    return (int) $group['ID'];
}

/** Group ids of a user, straight from the database (no session cache). */
function userGroups(int $userId): array
{
    global $connection;
    $groups = [];
    $rows = $connection->query("SELECT GROUP_ID FROM b_user_group WHERE USER_ID = {$userId} ORDER BY GROUP_ID");
    while ($row = $rows->fetch()) {
        $groups[] = (int) $row['GROUP_ID'];
    }

    return $groups;
}

function userIdByLogin(string $login): int
{
    global $connection;
    $row = $connection->query("SELECT ID FROM b_user WHERE LOGIN = '".$connection->getSqlHelper()->forSql($login)."'")->fetch();

    return (int) ($row['ID'] ?? 0);
}

/**
 * Rewrite the organizer group's file task on the admin folder, keeping every
 * other .access.php entry intact. Uses the same API the panel uses, so the
 * cache invalidation happens exactly as it does for a manual permission edit.
 */
function setAdminFolderTask(int $groupId, string $task): void
{
    global $APPLICATION;
    $accessFile = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/').'/bitrix/.access.php';
    $permissions = [];
    if (is_file($accessFile)) {
        $PERM = [];
        include $accessFile;
        if (isset($PERM['admin']) && is_array($PERM['admin'])) {
            $permissions = $PERM['admin'];
        }
    }
    $permissions['*'] = $permissions['*'] ?? 'D';
    $permissions[(string) $groupId] = $task;
    $APPLICATION->SetFileAccessPermission(ADMIN_FOLDER, $permissions, true);
}

function adminFolderTask(int $groupId): string
{
    global $APPLICATION;

    return (string) $APPLICATION->GetFileAccessPermission(ADMIN_FOLDER, [$groupId]);
}

/** Create a throwaway user with the given groups; returns [id, login, password]. */
function createProbe(array $groups): array
{
    global $connection;
    $login = 'uiprobe'.bin2hex(random_bytes(3));
    $password = 'UiProbe-2026-'.bin2hex(random_bytes(3)).'!';
    $user = new CUser();
    $user->Add([
        'LOGIN' => $login,
        'NAME' => 'UI',
        'LAST_NAME' => 'Probe',
        'EMAIL' => $login.'@example.test',
        'PASSWORD' => $password,
        'CONFIRM_PASSWORD' => $password,
        'ACTIVE' => 'Y',
        'GROUP_ID' => $groups,
    ]);
    $id = userIdByLogin($login);
    if ($id <= 0) {
        throw new RuntimeException('probe user was not created');
    }

    return [$id, $login, $password];
}

function deleteProbe(int $id): void
{
    global $connection;
    $connection->query("DELETE FROM b_user_group WHERE USER_ID = {$id}");
    $connection->query("DELETE FROM b_user_password WHERE USER_ID = {$id}");
    $connection->query("DELETE FROM b_user WHERE ID = {$id}");
}

function editFormUrl(int $elementId): string
{
    return BASE."/bitrix/admin/iblock_element_edit.php?lang=ru&type=eventhub&IBLOCK_ID=1&ID={$elementId}";
}

/** True when the standard element edit form is reachable for this session. */
function editFormOpens(string $jar, int $elementId): bool
{
    [$code, $page] = httpGet(editFormUrl($elementId), $jar);

    return $code === '200'
        && str_contains($page, 'form_element_1_form')
        && !str_contains($page, 'Редактирование запрещено')
        && !isLoginForm($page);
}

/**
 * Parse every control of the element edit form into [name, value] pairs.
 * Checkboxes/radios are included only when checked; selects contribute their
 * selected option. File inputs and buttons are skipped.
 */
function parseEditForm(string $html): array
{
    if (!preg_match('/<form\b[^>]*id="form_element_1_form".*?<\/form>/is', $html, $fm)) {
        throw new RuntimeException('element edit form not found on the page');
    }
    $form = $fm[0];

    $fields = [];
    if (preg_match_all('/<input\b[^>]*>/', $form, $m)) {
        foreach ($m[0] as $tag) {
            if (!preg_match('/\bname="([^"]+)"/', $tag, $nm)) {
                continue;
            }
            preg_match('/\btype="([^"]*)"/i', $tag, $tm);
            $type = strtolower($tm[1] ?? 'text');
            if (in_array($type, ['submit', 'button', 'image', 'reset', 'file'], true)) {
                continue;
            }
            if (in_array($type, ['checkbox', 'radio'], true) && !preg_match('/\bchecked/i', $tag)) {
                continue;
            }
            preg_match('/\bvalue="([^"]*)"/', $tag, $vm);
            $fields[] = [$nm[1], $vm[1] ?? ''];
        }
    }
    if (preg_match_all('/<select\b[^>]*>.*?<\/select>/is', $form, $m)) {
        foreach ($m[0] as $tag) {
            if (!preg_match('/\bname="([^"]+)"/', $tag, $nm)) {
                continue;
            }
            $value = '';
            if (preg_match_all('/<option\b[^>]*>/', $tag, $om)) {
                foreach ($om[0] as $otag) {
                    if (preg_match('/\bselected/i', $otag)) {
                        preg_match('/\bvalue="([^"]*)"/', $otag, $vv);
                        $value = $vv[1] ?? '';
                        break;
                    }
                }
            }
            $fields[] = [$nm[1], $value];
        }
    }
    if (preg_match_all('/<textarea\b[^>]*>.*?<\/textarea>/is', $form, $m)) {
        foreach ($m[0] as $tag) {
            if (!preg_match('/\bname="([^"]+)"/', $tag, $nm)) {
                continue;
            }
            preg_match('/^<textarea\b[^>]*>(.*)$/s', $tag, $cm);
            $fields[] = [$nm[1], html_entity_decode($cm[1] ?? '', ENT_QUOTES)];
        }
    }

    return $fields;
}

function fetchEditForm(string $jar, int $elementId): array
{
    [$code, $page] = httpGet(editFormUrl($elementId), $jar);
    // The edit page embeds the JS dictionary entry "Доступ запрещен", so the
    // rendered page title is the reliable marker of a successful open.
    if ($code !== '200' || !str_contains($page, 'Редактирование') || isLoginForm($page)) {
        throw new RuntimeException("edit form for element {$elementId} did not render");
    }

    return parseEditForm($page);
}

/** POST the parsed fields (plus $overrides) with a single save. */
function submitEditForm(string $jar, array $fields, array $overrides): void
{
    foreach ($overrides as $name => $value) {
        // Replace existing occurrences of the field (e.g. PROP[x][y]).
        $fields = array_values(array_filter(
            $fields,
            static fn (array $f): bool => $f[0] !== $name,
        ));
        $fields[] = [$name, $value];
    }

    $args = ['-b', $jar, '-c', $jar, '-o', '/tmp/ui-post.html', '-w', '%{http_code}', '-L'];
    foreach ($fields as [$name, $value]) {
        $args[] = '--data-urlencode';
        $args[] = "{$name}={$value}";
    }
    $args[] = '--data-urlencode';
    $args[] = 'save=Y';
    $args[] = BASE.'/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=1&type=eventhub&lang=ru';

    [$rc, $code] = curl($args);
    if ($rc !== 0 || $code !== '200') {
        throw new RuntimeException("save POST failed (http {$code})");
    }
    $page = (string) @file_get_contents('/tmp/ui-post.html');
    if (isAccessDenied($page) || str_contains($page, 'Редактирование запрещено')) {
        throw new RuntimeException('save was denied by permissions');
    }
}

function requireVersionBump(array $before, array $after, string $what): void
{
    if (!isset($before['sourceVersion'], $after['sourceVersion']) || (int) $after['sourceVersion'] <= (int) $before['sourceVersion']) {
        throw new RuntimeException(
            "version did not bump after {$what}: before=".var_export($before['sourceVersion'] ?? null, true)
            .' after='.var_export($after['sourceVersion'] ?? null, true),
        );
    }
}

function capacityFieldName(array $fields, int $propId): string
{
    foreach ($fields as [$name, ]) {
        if (str_starts_with($name, "PROP[{$propId}][")) {
            return $name;
        }
    }

    throw new RuntimeException("CAPACITY field PROP[{$propId}][...] not found in the form");
}

try {
    switch ($mode) {
        case 'access':
            // The permission matrix is proven here, not asserted in prose:
            // the organizer account must work with no administrators group,
            // and every grant it relies on must be shown to be load-bearing.
            $groupId = organizerGroupId();
            $organizerId = userIdByLogin(getenv('BITRIX_ORGANIZER_LOGIN') ?: 'organizer');
            if ($organizerId <= 0) {
                throw new RuntimeException('organizer login is missing');
            }
            $groups = userGroups($organizerId);
            if (in_array(1, $groups, true)) {
                throw new RuntimeException('organizer is still a member of the administrators group');
            }
            if (!in_array($groupId, $groups, true)) {
                throw new RuntimeException('organizer is not a member of the '.ORGANIZER_GROUP_NAME.' group');
            }
            $task = adminFolderTask($groupId);
            if ($task !== 'R') {
                throw new RuntimeException('organizer group file task on '.ADMIN_FOLDER.' is "'.$task.'", expected "R"');
            }
            ['element' => $elementId] = demoElement();

            $organizerJar = ensureOrganizerSession();
            if (!hasPanelAccess($organizerJar)) {
                throw new RuntimeException('organizer cannot open the panel');
            }
            if (!editFormOpens($organizerJar, $elementId)) {
                throw new RuntimeException('organizer cannot open the element edit form');
            }
            echo 'UI-ACCESS-ORGANIZER OK login='.(getenv('BITRIX_ORGANIZER_LOGIN') ?: 'organizer')
                .' user='.$organizerId.' groups='.implode(',', $groups)
                .' admin_group=absent file_task='.$task."\n";

            // Negative control 1: withdraw the group's file task R and the very
            // same account loses the panel and the form. This is the grant that
            // replaces group 1, so it must be load-bearing on its own.
            [$inGroupId, $inGroupLogin, $inGroupPassword] = createProbe([$groupId]);
            [$outsiderId, $outsiderLogin, $outsiderPassword] = createProbe([]);
            try {
                doLogin($inGroupLogin, $inGroupPassword);
                $probeJar = jarFor($inGroupLogin);
                if (!editFormOpens($probeJar, $elementId)) {
                    throw new RuntimeException('probe in the organizer group cannot open the form with task R');
                }
                doLogin($outsiderLogin, $outsiderPassword);
                $outsiderJar = jarFor($outsiderLogin);
                if (editFormOpens($outsiderJar, $elementId) || hasPanelAccess($outsiderJar)) {
                    throw new RuntimeException('a user outside the organizer group reached the panel');
                }
                echo 'UI-ACCESS-SCOPE OK organizer_group_only=yes outsider_denied=yes'."\n";

                setAdminFolderTask($groupId, 'D');
                // A fresh session, otherwise the previous request's permission
                // cache could answer for the withdrawn grant.
                doLogin($inGroupLogin, $inGroupPassword);
                $deniedPanel = !hasPanelAccess($probeJar);
                $deniedForm = !editFormOpens($probeJar, $elementId);
                setAdminFolderTask($groupId, 'R');
                doLogin($inGroupLogin, $inGroupPassword);
                $restored = editFormOpens($probeJar, $elementId);
                if (!$deniedPanel || !$deniedForm) {
                    throw new RuntimeException('withdrawn file task R did not deny the panel and the form');
                }
                if (!$restored) {
                    throw new RuntimeException('form still denied after restoring file task R');
                }
                echo 'UI-ACCESS-NEGATIVE OK file_task_withdrawn=denied file_task_restored=allowed'."\n";
            } finally {
                // Never leave a withdrawn grant behind, even on failure.
                setAdminFolderTask($groupId, 'R');
                deleteProbe($inGroupId);
                deleteProbe($outsiderId);
            }

            // The demo organizer must not manage accounts: the panel user pages
            // are refused and a forced POST changes nothing.
            $adminLogin = 'admin';
            $adminId = userIdByLogin($adminLogin);
            $before = $connection->query("SELECT NAME FROM b_user WHERE ID = {$adminId}")->fetch();
            foreach (['user_admin.php?lang=ru', 'user_edit.php?lang=ru&ID='.$adminId, 'group_admin.php?lang=ru'] as $page) {
                [$code, $body] = httpGet(BASE.'/bitrix/admin/'.$page, $organizerJar);
                if ($code !== '200' || !isAccessDenied($body)) {
                    throw new RuntimeException('organizer reached '.$page.' instead of being denied');
                }
            }
            [, $editPage] = httpGet(BASE.'/bitrix/admin/user_edit.php?lang=ru&ID='.$adminId, $organizerJar);
            preg_match('/name="sessid"[^>]*value="([^"]+)"/', $editPage, $sm);
            $postArgs = [
                '-b', $organizerJar, '-c', $organizerJar, '-o', '/tmp/ui-user-post.html', '-w', '%{http_code}',
                '--data-urlencode', 'sessid='.($sm[1] ?? ''),
                '--data-urlencode', 'save=Y',
                '--data-urlencode', 'ID='.$adminId,
                '--data-urlencode', 'LOGIN='.$adminLogin,
                '--data-urlencode', 'NAME=UI-probe-must-not-apply',
                BASE.'/bitrix/admin/user_edit.php?lang=ru&ID='.$adminId,
            ];
            [$rc, $code] = curl($postArgs);
            $postBody = (string) @file_get_contents('/tmp/ui-user-post.html');
            $after = $connection->query("SELECT NAME FROM b_user WHERE ID = {$adminId}")->fetch();
            if ($rc !== 0 || $code !== '200' || !isAccessDenied($postBody)) {
                throw new RuntimeException('organizer POST to user_edit was not denied');
            }
            if (($before['NAME'] ?? null) !== ($after['NAME'] ?? null)) {
                throw new RuntimeException('organizer POST to user_edit changed the target user');
            }
            echo 'UI-ACCESS-USER-MANAGEMENT OK pages=denied post=denied data=unchanged'."\n";
            break;

        case 'show':
            ['element' => $elementId] = demoElement();
            $item = exportItem($elementId);
            echo 'element='.$elementId
                .' capacity='.var_export($item['capacity'] ?? null, true)
                .' published='.var_export((bool) ($item['published'] ?? false), true)
                .' version='.var_export($item['sourceVersion'] ?? null, true)."\n";
            break;

        case 'login':
            $jar = ensureOrganizerSession();
            echo 'UI-LOGIN OK login='.((getenv('BITRIX_ORGANIZER_LOGIN') ?: 'organizer')).' panel=yes'."\n";
            break;

        case 'save-capacity':
            $target = (int) ($argv[2] ?? 0);
            if ($target <= 0) {
                throw new RuntimeException('usage: ui-admin-check.php save-capacity <N>');
            }
            $jar = ensureOrganizerSession();
            ['element' => $elementId, 'capacityProp' => $propId] = demoElement();
            $before = exportItem($elementId);
            if ((int) ($before['capacity'] ?? -1) === $target && (bool) $before['published']) {
                echo "UI-SAVE-CAPACITY OK element={$elementId} capacity={$target} (already applied)\n";
                break;
            }
            $fields = fetchEditForm($jar, $elementId);
            $capacityField = capacityFieldName($fields, $propId);
            submitEditForm($jar, $fields, [$capacityField => (string) $target]);
            $after = exportItem($elementId);
            if ((int) ($after['capacity'] ?? -1) !== $target) {
                throw new RuntimeException('capacity after save is '.var_export($after['capacity'] ?? null, true));
            }
            if (($after['published'] ?? null) !== ($before['published'] ?? null)) {
                throw new RuntimeException('publication state changed unexpectedly during the capacity save');
            }
            requireVersionBump($before, $after, 'capacity save');
            echo "UI-SAVE-CAPACITY OK element={$elementId} capacity={$target} version={$after['sourceVersion']} published=".var_export((bool) $after['published'], true)."\n";
            break;

        case 'unpublish':
            $jar = ensureOrganizerSession();
            ['element' => $elementId] = demoElement();
            $before = exportItem($elementId);
            if (!(bool) ($before['published'] ?? true)) {
                echo "UI-UNPUBLISH OK element={$elementId} (already applied)\n";
                break;
            }
            $fields = fetchEditForm($jar, $elementId);
            // The form carries a hidden ACTIVE=N plus a checkbox ACTIVE=Y.
            // Unpublishing means dropping the checked checkbox value.
            $fields = array_values(array_filter(
                $fields,
                static fn (array $f): bool => !($f[0] === 'ACTIVE' && $f[1] === 'Y'),
            ));
            submitEditForm($jar, $fields, []);
            $after = exportItem($elementId);
            if ((bool) ($after['published'] ?? true)) {
                throw new RuntimeException('event is still published after the unpublish save');
            }
            requireVersionBump($before, $after, 'unpublish save');
            echo "UI-UNPUBLISH OK element={$elementId} version={$after['sourceVersion']} capacity=".var_export($after['capacity'] ?? null, true)."\n";
            break;

        case 'restore':
            $jar = ensureOrganizerSession();
            ['element' => $elementId, 'capacityProp' => $propId] = demoElement();
            $before = exportItem($elementId);
            if ((int) ($before['capacity'] ?? -1) === 100 && (bool) ($before['published'] ?? false)) {
                echo "UI-RESTORE OK element={$elementId} (already at seed state)\n";
                break;
            }
            $fields = fetchEditForm($jar, $elementId);
            $capacityField = capacityFieldName($fields, $propId);
            $overrides = [$capacityField => '100'];
            // Re-check the ACTIVE checkbox (hidden N stays, Y must be present).
            $hasActiveYes = false;
            foreach ($fields as [$name, $value]) {
                if ($name === 'ACTIVE' && $value === 'Y') {
                    $hasActiveYes = true;
                }
            }
            if (!$hasActiveYes) {
                $overrides['ACTIVE'] = 'Y';
            }
            submitEditForm($jar, $fields, $overrides);
            $after = exportItem($elementId);
            if ((int) ($after['capacity'] ?? -1) !== 100 || !(bool) ($after['published'] ?? false)) {
                throw new RuntimeException(
                    'restore did not reach the seed state: capacity='.var_export($after['capacity'] ?? null, true)
                    .' published='.var_export($after['published'] ?? null, true),
                );
            }
            echo "UI-RESTORE OK element={$elementId} capacity=100 published=true version={$after['sourceVersion']}"."\n";
            break;
    }
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}
