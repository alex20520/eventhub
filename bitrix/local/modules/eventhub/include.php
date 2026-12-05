<?php

declare(strict_types=1);

\Bitrix\Main\Loader::registerNamespace('EventHub', __DIR__.'/lib');

AddEventHandler('iblock', 'OnIBlockPropertyBuildList', [
    \EventHub\Property\ProgrammeItemsProperty::class,
    'description',
]);
AddEventHandler('iblock', 'OnIBlockPropertyBuildList', [
    \EventHub\Property\DateTimeProperty::class, 'description',
]);
AddEventHandler('iblock', 'OnIBlockPropertyBuildList', [
    \EventHub\Property\DateTimeProperty::class, 'timezoneDescription',
]);
AddEventHandler('iblock', 'OnIBlockPropertyBuildList', [
    \EventHub\Property\RublePriceProperty::class, 'description',
]);
AddEventHandler('iblock', 'OnIBlockPropertyBuildList', [
    \EventHub\Property\RublePriceProperty::class, 'currencyDescription',
]);
foreach (['description', 'longDescription', 'inheritDescription'] as $description) {
    AddEventHandler('iblock', 'OnIBlockPropertyBuildList', [
        \EventHub\Property\ContentTextProperty::class, $description,
    ]);
}

foreach (['OnBeforeIBlockElementAdd', 'OnBeforeIBlockElementUpdate'] as $event) {
    AddEventHandler('iblock', $event, [
        \EventHub\Property\ProgrammeItemsProperty::class,
        'beforeSave',
    ]);
    AddEventHandler('iblock', $event, [
        \EventHub\Content\EventTiming::class,
        'beforeSave',
    ]);
    AddEventHandler('iblock', $event, [
        \EventHub\Property\ContentTextProperty::class,
        'beforeSave',
    ]);
}
