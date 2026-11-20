<?php

declare(strict_types=1);

namespace EventHub\Migration;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

final class HistoryTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_eventhub_migration';
    }

    public static function getMap(): array
    {
        return [
            new StringField('VERSION', ['primary' => true, 'required' => true, 'size' => 190]),
            new StringField('CHECKSUM', ['required' => true, 'size' => 64]),
            new DatetimeField('APPLIED_AT', ['required' => true, 'default_value' => static fn () => new DateTime()]),
        ];
    }
}
