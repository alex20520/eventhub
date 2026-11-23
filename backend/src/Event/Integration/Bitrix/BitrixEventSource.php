<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Owns the external HTTP request to the protected Bitrix export and the
 * source-format envelope check. Individual snapshot validation happens in
 * EventData so a single bad event does not reject its valid neighbours.
 */
final readonly class BitrixEventSource
{
    public const SCHEMA_VERSION = 2;

    public function __construct(
        private HttpClientInterface $client,
        #[Autowire(env: 'BITRIX_API_URL')] private string $url,
        #[Autowire(env: 'BITRIX_API_SECRET')] private string $secret,
    ) {
    }

    /** @return list<array<string, mixed>> raw snapshots exactly as exported */
    public function fetchSnapshots(?string $sourceId = null): array
    {
        $response = $this->client->request('GET', $this->url, [
            'headers' => ['X-Integration-Secret' => $this->secret],
            'query' => null === $sourceId ? [] : ['id' => $sourceId],
            'timeout' => 10,
            'max_duration' => 15,
            'max_redirects' => 0,
        ])->toArray();
        if (self::SCHEMA_VERSION !== ($response['schemaVersion'] ?? null) || !isset($response['items']) || !is_array($response['items']) || !array_is_list($response['items'])) {
            throw new \UnexpectedValueException('Unsupported event response');
        }

        return $response['items'];
    }
}
