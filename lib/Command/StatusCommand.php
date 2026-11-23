<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\HashService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** occ nextsync:status - how many photos/videos are hashed and how many are left. */
class StatusCommand extends Command {
    public function __construct(private HashService $hashes) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('nextsync:status')->setDescription('Show how many photos and videos have been hashed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $counts = $this->hashes->counts();
        $output->writeln('Hashed:  ' . $counts['hashed']);
        $output->writeln('Pending: ' . $this->hashes->pendingCount());
        $output->writeln('Failed:  ' . $counts['failed'] . ' (unreadable; retried when the file changes)');
        return self::SUCCESS;
    }
}
