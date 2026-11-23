<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Delivery\ContentOutboxTable;

return static function (): void {
    $connection = Application::getConnection();
    if (!$connection->isTableExists(ContentOutboxTable::getTableName())) {
        ContentOutboxTable::getEntity()->createDbTable();
    }
};
