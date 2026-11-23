<?php

declare(strict_types=1);

use EventHub\Delivery\ContentDelivery;

$url = getenv('BITRIX_WEBHOOK_URL');
$secret = getenv('BITRIX_API_SECRET');
if (!$url || !$secret) {
    fwrite(STDERR, "Bitrix delivery requires BITRIX_WEBHOOK_URL and BITRIX_API_SECRET\n");
    exit(1);
}

$once = in_array('--once', $argv, true);
$interval = max(1, (int) (getenv('BITRIX_DELIVERY_INTERVAL') ?: 10));
while (!is_file('/var/www/html/.eventhub-installed')) {
    if ($once) {
        exit(1);
    }
    sleep($interval);
}

require __DIR__.'/bootstrap.php';
$delivery = new ContentDelivery($url, $secret);
do {
    try {
        $worked = $delivery->workOne();
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'Content delivery could not process the queue ('.get_debug_type($exception).")\n");
        if ($once) {
            exit(1);
        }
        $worked = false;
    }
    if (!$worked && !$once) {
        sleep($interval);
    }
} while (!$once);
