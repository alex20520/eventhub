<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    // Разрешаем только заданные сервисы; после пересоздания контейнеров их IP меняются.
    if ($proxyHosts = $context['TRUSTED_PROXY_HOST'] ?? null) {
        $addresses = [];
        foreach (explode(',', $proxyHosts) as $hostname) {
            $hostname = trim($hostname);
            if ('' !== $hostname) {
                array_push($addresses, ...(gethostbynamel($hostname) ?: []));
            }
        }
        $_SERVER['SYMFONY_TRUSTED_PROXIES'] = $_ENV['SYMFONY_TRUSTED_PROXIES'] = implode(',', array_unique($addresses));
    }

    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
