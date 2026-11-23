<?php

declare(strict_types=1);

namespace EventHub\Delivery;

use Bitrix\Main\Application;

final readonly class ContentDelivery
{
    private const LOCK = 'eventhub.content-delivery';

    public function __construct(private string $url, private string $secret) {}

    public function workOne(): bool
    {
        $connection = Application::getConnection();
        $lock = $connection->query("SELECT GET_LOCK('".self::LOCK."', 0) AS LOCKED")->fetch();
        if ((int) ($lock['LOCKED'] ?? 0) !== 1) {
            return false;
        }

        try {
            $table = ContentOutboxTable::getTableName();
            $item = $connection->query(
                'SELECT ID, SOURCE_ID, ATTEMPTS FROM '.$table.'
                 WHERE AVAILABLE_AT IS NULL OR AVAILABLE_AT <= CURRENT_TIMESTAMP
                 ORDER BY ID LIMIT 1',
            )->fetch();
            if (!$item) {
                return false;
            }

            $id = (int) $item['ID'];
            $error = $this->send($id, (string) $item['SOURCE_ID']);
            if ($error === null) {
                $connection->queryExecute('DELETE FROM '.$table.' WHERE ID = '.$id);
            } else {
                $attempts = (int) $item['ATTEMPTS'] + 1;
                $delay = min(300, 10 * (2 ** min($attempts - 1, 5)));
                $diagnostic = $connection->getSqlHelper()->forSql($error);
                $connection->queryExecute(
                    'UPDATE '.$table.' SET ATTEMPTS = '.$attempts.
                    ', AVAILABLE_AT = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL '.$delay.' SECOND)'.
                    ", LAST_ERROR = '".$diagnostic."' WHERE ID = ".$id,
                );
                fwrite(STDERR, "Content notification {$id} will retry: {$error}\n");
            }

            return true;
        } finally {
            $connection->query("SELECT RELEASE_LOCK('".self::LOCK."')");
        }
    }

    private function send(int $id, string $sourceId): ?string
    {
        $request = curl_init($this->url);
        curl_setopt_array($request, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'schemaVersion' => 1,
                'eventId' => 'bitrix-'.$id,
                'sourceId' => $sourceId,
            ], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Integration-Secret: '.$this->secret],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_WRITEFUNCTION => static fn (\CurlHandle $handle, string $body): int => strlen($body),
        ]);
        if (false === curl_exec($request)) {
            return 'transport';
        }

        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);

        return $status === 202 ? null : 'HTTP '.$status;
    }
}
