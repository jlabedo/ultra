<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RefreshFamilyCommand extends Command
{
    public function __construct(
        string $name,
        private readonly PostgresCacheRefresh $cache,
        private readonly RefreshWorker $worker,
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->addArgument('family', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $family = (string) $input->getArgument('family');
        if ('ultra:cache-refresh:backfill' === $this->getName()) {
            $this->cache->backfill($family, $this->worker);
        } else {
            $this->worker->handler($family);
            $this->cache->activateFamily($family);
        }
        return Command::SUCCESS;
    }
}
