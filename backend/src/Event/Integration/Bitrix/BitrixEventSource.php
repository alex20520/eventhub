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
        ]);
        $document = $response->toArray();
        if (self::SCHEMA_VERSION !== ($document['schemaVersion'] ?? null) || !isset($document['items']) || !is_array($document['items']) || !array_is_list($document['items'])) {
            throw new \UnexpectedValueException('Unsupported event response');
        }
        // Keep {} distinct from [] inside the new structured field.
        $typed = json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR);
        if (!$typed instanceof \stdClass || !is_array($typed->items ?? null)) {
            throw new \UnexpectedValueException('Unsupported event response');
        }
        foreach ($document['items'] as $index => &$item) {
            if (is_array($item) && array_key_exists('programmeItems', $item)) {
                $item['programmeItems'] = $typed->items[$index]->programmeItems;
            }
        }
        unset($item);

        return $document['items'];
    }
}
