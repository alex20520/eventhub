<?php

declare(strict_types=1);

return static function (): void {
    if (!\Bitrix\Main\ModuleManager::isModuleInstalled('eventhub')) {
        require_once $_SERVER['DOCUMENT_ROOT'].'/local/modules/eventhub/install/index.php';
        (new eventhub())->DoInstall();
    }
    // Schema migration: keep any existing content and structure.
    if (!CIBlockType::GetByID('eventhub')->Fetch()) {
        $type = new CIBlockType();
        if (!$type->Add(['ID' => 'eventhub', 'SECTIONS' => 'N', 'IN_RSS' => 'N', 'SORT' => 100,
            'LANG' => ['ru' => ['NAME' => 'EventHub'], 'en' => ['NAME' => 'EventHub']]])) {
            throw new RuntimeException('Cannot create event content type');
        }
    }
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        $sites = CSite::GetList();
        $site = $sites->Fetch();
        if (!$site) {
            $siteManager = new CSite();
            $siteId = $siteManager->Add(['LID' => 's1', 'ACTIVE' => 'Y', 'SORT' => 1, 'DEF' => 'Y',
                'NAME' => 'EventHub', 'DIR' => '/', 'LANGUAGE_ID' => 'ru', 'CHARSET' => 'UTF-8',
                'FORMAT_DATE' => 'DD.MM.YYYY', 'FORMAT_DATETIME' => 'DD.MM.YYYY HH:MI:SS']);
            if (!$siteId) {
                throw new RuntimeException('Cannot create site');
            }
        } else {
            $siteId = $site['LID'];
        }
        $manager = new CIBlock();
        $blockId = $manager->Add(['IBLOCK_TYPE_ID' => 'eventhub', 'NAME' => 'Мероприятия',
            'XML_ID' => 'eventhub-events', 'CODE' => 'events', 'ACTIVE' => 'Y', 'SITE_ID' => [$siteId],
            'GROUP_ID' => [1 => 'X', 2 => 'R']]);
        if (!$blockId) {
            throw new RuntimeException('Cannot create event infoblock');
        }
    } else {
        $blockId = (int) $block['ID'];
    }
    foreach (['STARTS_AT' => 'Начало (RFC3339)', 'TIMEZONE' => 'Часовой пояс (IANA)', 'CAPACITY' => 'Вместимость'] as $code => $name) {
        if (!CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch()) {
            $property = new CIBlockProperty();
            if (!$property->Add(['IBLOCK_ID' => $blockId, 'CODE' => $code, 'NAME' => $name,
                'ACTIVE' => 'Y', 'IS_REQUIRED' => 'Y', 'PROPERTY_TYPE' => $code === 'CAPACITY' ? 'N' : 'S'])) {
                throw new RuntimeException('Cannot create event property '.$code);
            }
        }
    }
};
