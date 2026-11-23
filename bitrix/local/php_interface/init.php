<?php

declare(strict_types=1);

// Project autoloading is also needed before the first schema migration.
require_once dirname(__DIR__).'/modules/eventhub/include.php';

AddEventHandler('iblock', 'OnAfterIBlockElementAdd', [
    \EventHub\EventHandler\EventUpdateHandler::class,
    'onAfterAdd',
]);

AddEventHandler('iblock', 'OnAfterIBlockElementUpdate', [
    \EventHub\EventHandler\EventUpdateHandler::class,
    'onAfterUpdate',
]);

AddEventHandler('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', [
    \EventHub\EventHandler\EventUpdateHandler::class,
    'onAfterPropertyUpdate',
]);
