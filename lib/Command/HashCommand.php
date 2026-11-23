<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\HashService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** occ nextsync:hash - hash every photo/video now instead of waiting for the background job. */
class HashCommand extends Command {
    public function __construct(
        private HashService $hashes,
        private ActivityService $activity,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('nextsync:hash')
            ->setDescription('Compute SHA-1 hashes for all photos and videos that do not have one yet')
            ->addOption('reset', null, InputOption::VALUE_NONE, 'Forget all stored hashes and start over')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Stop after this many files (0 = all)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        if ($input->getOption('reset')) {
            $this->hashes->reset();
            $output->writeln('Cleared stored hashes.');
        }
        $removed = $this->hashes->cleanupOrphans(PHP_INT_MAX);
        if ($removed > 0) {
            $output->writeln("Removed $removed hashes of deleted files.");
        }

        $limit = max(0, (int)$input->getOption('limit'));
        $total = $this->hashes->pendingCount();
        if ($limit > 0) {
            $total = min($total, $limit);
        }
        if ($total === 0) {
            $output->writeln('Everything is already hashed.');
            return self::SUCCESS;
        }

        $this->activity->start('occ');
        try {
            $tally = $this->hashAll($output, $total);
        } finally {
            $this->activity->finish();
        }
        foreach ($tally as $result => $n) {
            $output->writeln(sprintf('  %-10s %d', $result, $n));
        }
        return self::SUCCESS;
    }

    private function hashAll(OutputInterface $output, int $total): array {
        $tally = [];
        $done = 0;
        $progress = new ProgressBar($output, $total);
        $progress->start();
        while ($done < $total) {
            $ids = $this->hashes->pendingFileIds(min(500, $total - $done));
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                $result = $this->hashes->hashFileId($id);
                $tally[$result] = ($tally[$result] ?? 0) + 1;
                $done++;
                $progress->advance();
            }
        }
        $progress->finish();
        $output->writeln('');
        return $tally;
    }
}
