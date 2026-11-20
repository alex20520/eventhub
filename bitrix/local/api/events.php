<?php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
$secret = getenv('BITRIX_API_SECRET');
if (!$secret || !hash_equals($secret, $_SERVER['HTTP_X_INTEGRATION_SECRET'] ?? '')) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';
try {
    \Bitrix\Main\Loader::includeModule('iblock');
    $id = $_GET['id'] ?? null;
    if ($id !== null && !is_string($id)) {
        throw new \InvalidArgumentException('invalid_id');
    }
    $items = (new \EventHub\Content\EventRepository())->published($id);
    echo json_encode(['schemaVersion' => 1, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (\InvalidArgumentException) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_id']);
} catch (\Throwable) {
    http_response_code(503);
    echo json_encode(['error' => 'content_unavailable']);
}
