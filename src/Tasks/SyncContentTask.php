<?php

namespace BradTipper\TrackedContent\Tasks;

use BradTipper\TrackedContent\Sync\Synchroniser;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/** `sake tasks:tracked-content-sync [--dry-run] [--force] [--collection=work] [--page=help/billing]` */
class SyncContentTask extends BuildTask
{
    protected static string $commandName = 'tracked-content-sync';

    protected string $title = 'Sync content from JSON/YAML files';

    protected static string $description = 'Creates and updates pages, blocks, records and taxonomies from the committed content files.';

    public function getOptions(): array
    {
        return [
            new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would change without writing'),
            new InputOption('force', null, InputOption::VALUE_NONE, 'Re-sync records even if their file has not changed'),
            new InputOption('collection', null, InputOption::VALUE_REQUIRED, 'Only sync this collection'),
            new InputOption('page', null, InputOption::VALUE_REQUIRED, 'Only sync the page at this slug, e.g. help/billing'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $report = (new Synchroniser($output))->syncAll(
            (bool) $input->getOption('dry-run'),
            (bool) $input->getOption('force'),
            $input->getOption('collection') ?: null,
            $input->getOption('page') ?: null,
        );
        return $report->errors ? Command::FAILURE : Command::SUCCESS;
    }
}
