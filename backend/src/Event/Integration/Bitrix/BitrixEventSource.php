<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

use App\Event\EventContent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class BitrixEventSource
{
    public function __construct(
        private HttpClientInterface $client,
        #[Autowire(env: 'BITRIX_API_URL')] private string $url,
        #[Autowire(env: 'BITRIX_API_SECRET')] private string $secret,
    ) {
    }

    /** @return list<EventContent> */
    public function fetchEvents(): array
    {
        $response = $this->client->request('GET', $this->url, [
            'headers' => ['X-Integration-Secret' => $this->secret],
            'timeout' => 10,
            'max_duration' => 15,
            'max_redirects' => 0,
        ])->toArray();
        if (1 !== ($response['schemaVersion'] ?? null) || !isset($response['items']) || !is_array($response['items']) || !array_is_list($response['items'])) {
            throw new \UnexpectedValueException('Unsupported event response');
        }

        return array_map(static function (mixed $item): EventContent {
            $data = EventData::validate($item);

            return new EventContent(
                sourceId: $data['sourceId'],
                title: $data['title'],
                description: $data['description'],
                startsAt: new \DateTimeImmutable($data['startsAt']),
                timezone: $data['timezone'],
                capacity: $data['capacity'],
            );
        }, $response['items']);
    }
}
