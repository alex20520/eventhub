<?php

declare(strict_types=1);

namespace App\Command;

use Nelmio\ApiDocBundle\Render\RenderOpenApi;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:openapi:export', description: 'Export or verify the canonical EventHub OpenAPI contract')]
final class ExportOpenApiCommand extends Command
{
    public function __construct(#[Autowire(service: 'nelmio_api_doc.render_docs')] private readonly RenderOpenApi $renderer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('check', null, InputOption::VALUE_NONE, 'Fail instead of writing when the committed contract is stale')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Contract path', dirname(__DIR__, 2).'/openapi/eventhub.yaml');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getOption('output');
        if (!is_string($path) || '' === $path) {
            throw new \InvalidArgumentException('The output path must be a non-empty string');
        }
        $contract = rtrim($this->renderer->render(RenderOpenApi::YAML, 'default'), "\r\n")."\n";

        if ($input->getOption('check')) {
            if (!is_file($path) || $contract !== file_get_contents($path)) {
                $output->writeln('<error>OpenAPI contract is stale; run app:openapi:export and commit it with the API change.</error>');

                return Command::FAILURE;
            }
            $output->writeln('OpenAPI contract is up to date.');

            return Command::SUCCESS;
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create OpenAPI output directory: '.$directory);
        }
        $temporary = tempnam($directory, '.eventhub-openapi-');
        if (false === $temporary) {
            throw new \RuntimeException('Cannot create a temporary OpenAPI file');
        }
        try {
            if (false === file_put_contents($temporary, $contract)) {
                throw new \RuntimeException('Cannot write the OpenAPI contract');
            }
            if (!rename($temporary, $path)) {
                throw new \RuntimeException('Cannot replace the OpenAPI contract');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        $output->writeln('OpenAPI contract exported to '.$path);

        return Command::SUCCESS;
    }
}
