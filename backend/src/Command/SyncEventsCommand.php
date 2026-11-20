<?php

declare(strict_types=1);

namespace App\Command;

use App\Content\EventData;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(name: 'app:events:sync', description: 'Import published content from Bitrix')]
final class SyncEventsCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly HttpClientInterface $client,
        #[Autowire(env: 'BITRIX_API_URL')] private readonly string $url,
        #[Autowire(env: 'BITRIX_API_SECRET')] private readonly string $secret,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $response = $this->client->request('GET', $this->url, [
                'headers' => ['X-Integration-Secret' => $this->secret],
                'timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0,
            ])->toArray();
            if (($response['schemaVersion'] ?? null) !== 1 || !isset($response['items']) || !is_array($response['items']) || !array_is_list($response['items'])) {
                throw new \UnexpectedValueException('Unsupported event response');
            }
            $items = array_map(EventData::validate(...), $response['items']);
            $this->connection->transactional(function (Connection $db) use ($items): void {
                foreach ($items as $item) {
                    $db->executeStatement('INSERT INTO event_content (source_id,title,description,starts_at,timezone,capacity)
                        VALUES (:sourceId,:title,:description,:startsAt,:timezone,:capacity)
                        ON CONFLICT (source_id) DO UPDATE SET title=EXCLUDED.title, description=EXCLUDED.description,
                        starts_at=EXCLUDED.starts_at, timezone=EXCLUDED.timezone, capacity=EXCLUDED.capacity, imported_at=CURRENT_TIMESTAMP', $item);
                }
            });
            $output->writeln('Imported events: '.count($items));
            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            // Do not expose request headers, URLs containing credentials, or raw source content.
            $output->writeln('<error>Content import failed ('.get_debug_type($exception).'). Previous content preserved.</error>');
            return Command::FAILURE;
        }
    }
}
