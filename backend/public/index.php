<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    // Resolve on every HTTP request: Compose may recreate the proxy with a new IP.
    // Failed DNS resolution leaves no trusted proxies, so direct clients cannot spoof headers.
    if ($proxyHost = $context['TRUSTED_PROXY_HOST'] ?? null) {
        $_SERVER['SYMFONY_TRUSTED_PROXIES'] = $_ENV['SYMFONY_TRUSTED_PROXIES'] = implode(',', gethostbynamel($proxyHost) ?: []);
    }

    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
