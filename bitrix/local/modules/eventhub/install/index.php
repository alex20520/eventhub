<?php

class eventhub extends CModule
{
    public $MODULE_ID = 'eventhub';
    public $MODULE_NAME = 'EventHub';
    public $MODULE_DESCRIPTION = 'Контент и интеграция EventHub';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;

    public function __construct()
    {
        require __DIR__.'/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
    }

    public function DoInstall(): void
    {
        \Bitrix\Main\ModuleManager::registerModule($this->MODULE_ID);
    }

    public function DoUninstall(): void
    {
        // Content and migration history must survive module unregistration.
        \Bitrix\Main\ModuleManager::unRegisterModule($this->MODULE_ID);
    }
}
