<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Delivery\ContentOutboxTable;

return static function (): void {
    $connection = Application::getConnection();
    $table = ContentOutboxTable::getTableName();
    $fields = $connection->getTableFields($table);

    foreach ([
        'ATTEMPTS' => 'INT NOT NULL DEFAULT 0',
        'AVAILABLE_AT' => 'DATETIME NULL',
        'LAST_ERROR' => 'VARCHAR(255) NULL',
    ] as $name => $definition) {
        if (!isset($fields[$name])) {
            $connection->queryExecute('ALTER TABLE '.$table.' ADD COLUMN '.$name.' '.$definition);
        }
    }
};
