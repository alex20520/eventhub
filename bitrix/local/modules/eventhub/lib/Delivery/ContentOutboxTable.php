<?php

declare(strict_types=1);

namespace EventHub\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class ContentOutboxTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_eventhub_content_outbox';
    }

    public static function getMap(): array
    {
        return [
            new IntegerField('ID', ['primary' => true, 'autocomplete' => true]),
            new StringField('SOURCE_ID', ['required' => true, 'size' => 20]),
        ];
    }
}
