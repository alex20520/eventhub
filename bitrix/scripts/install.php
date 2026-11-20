<?php

// Local development bootstrap for the pinned standard distribution.
declare(strict_types=1);

$root = '/var/www/html';
if (is_file($root.'/.eventhub-installed')) {
    echo "Bitrix already installed\n";
    exit(0);
}
$cookies = [];
$request = static function (?array $fields = null) use (&$cookies): string {
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($cookies) {
        $headers[] = 'Cookie: '.implode('; ', $cookies);
    }
    $context = stream_context_create(['http' => [
        'method' => $fields === null ? 'GET' : 'POST',
        'header' => implode("\r\n", $headers),
        'content' => $fields === null ? '' : http_build_query($fields),
        'timeout' => 120,
    ]]);
    $html = file_get_contents('http://localhost/', false, $context);
    if ($html === false) {
        throw new RuntimeException('Bitrix installer request failed');
    }
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $header, $match)) {
            $cookies[$match[1]] = $match[1].'='.$match[2];
        }
    }
    return $html;
};
$parse = static function (string $html): array {
    preg_match_all('/<input\b[^>]*>/i', $html, $inputs);
    $fields = [];
    foreach ($inputs[0] as $input) {
        preg_match_all('/([\w-]+)="([^"]*)"/', $input, $attributes, PREG_SET_ORDER);
        $values = [];
        foreach ($attributes as $attribute) {
            $values[$attribute[1]] = html_entity_decode($attribute[2], ENT_QUOTES, 'UTF-8');
        }
        if (isset($values['name']) && !in_array($values['type'] ?? '', ['submit', 'button'], true)) {
            $fields[$values['name']] = $values['value'] ?? '';
        }
    }
    return $fields;
};
$html = $request();
$fields = [];
$previous = '';
$repeats = 0;
for ($attempt = 0; $attempt < 150; ++$attempt) {
    $parsed = $parse($html);
    if ($parsed) {
        $fields = $parsed;
    }
    $step = $fields['CurrentStepID'] ?? '';
    if ($step === 'select_wizard') {
        // No public Bitrix solution is needed: Next.js owns the public interface.
        file_put_contents($root.'/index.php', '<?php header("Location: /bitrix/admin/");');
        file_put_contents($root.'/.eventhub-installed', "standard\n");
        echo "Bitrix installed; admin created\n";
        exit(0);
    }
    if ($step === '') {
        throw new RuntimeException('Unexpected Bitrix installer response');
    }
    $fields['StepNext'] = 'Далее';
    if ($step === 'check_license_key') {
        $fields['__wiz_lic_key_variant'] = ''; // No external product registration.
    }
    if ($step === 'create_database') {
        $fields = array_replace($fields, [
            '__wiz_host' => 'bitrix-db', '__wiz_create_user' => 'N',
            '__wiz_user' => 'bitrix', '__wiz_password' => getenv('BITRIX_DB_PASSWORD'),
            '__wiz_create_database' => 'N', '__wiz_database' => 'bitrix',
        ]);
    }
    if ($step === 'create_admin') {
        $password = getenv('BITRIX_ADMIN_PASSWORD') ?: 'EventHub-local-2026!';
        $fields = array_replace($fields, [
            '__wiz_login' => 'admin', '__wiz_admin_password' => $password,
            '__wiz_admin_password_confirm' => $password,
            '__wiz_email' => 'admin@example.test', '__wiz_user_name' => 'EventHub',
            '__wiz_user_surname' => 'Development',
        ]);
    }
    if (preg_match("/\.Post\(\{'nextStep': '([^']*)', 'nextStepStage': '([^']*)'/", $html, $match)) {
        $fields['__wiz_nextStep'] = $match[1];
        $fields['__wiz_nextStepStage'] = $match[2];
    }
    $position = $step.':'.($fields['__wiz_nextStep'] ?? '').':'.($fields['__wiz_nextStepStage'] ?? '');
    $repeats = $position === $previous ? $repeats + 1 : 0;
    if ($repeats > 2) {
        throw new RuntimeException('Bitrix installer stalled at '.$step.'; inspect container logs and installation requirements');
    }
    $previous = $position;
    echo 'Installing: '.$position."\n";
    $html = $request($fields);
}
throw new RuntimeException('Bitrix installer step limit reached');
