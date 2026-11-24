<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\HashService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ nextsync:hash - hash photos and videos now instead of waiting for the background job.
 *
 *   --mode=delta        (default) new, changed, unconfirmed and EXIF-not-read files; same as the background job
 *   --mode=incremental  only files that have never been hashed (fastest)
 *   --mode=full         re-read every photo and video and correct anything that differs
 *   --user=<uid>        only that user's own files
 *   --dry-run           show what each mode would process, change nothing
 *   --reset             forget every stored hash first (then hashes everything)
 */
class HashCommand extends Command {
    public function __construct(
        private HashService $hashes,
        private ActivityService $activity,
        private IUserManager $userManager,
    ) {
        parent::__construct();
    }

    /** Subclasses (nextsync:delta, :incremental, :full) return their mode; nextsync:hash takes --mode. */
    protected function fixedMode(): ?string {
        return null;
    }

    protected function configure(): void {
        $fixed = $this->fixedMode();
        if ($fixed === null) {
            $this->setName('nextsync:hash')
                ->setDescription('Hash photos and videos now: delta (default), incremental or full')
                ->addOption('mode', 'm', InputOption::VALUE_REQUIRED,
                    'delta: new, changed, unconfirmed or EXIF-not-read files (default, same as the background job); '
                    . 'incremental: only never-hashed files; full: re-read every photo and video', HashService::MODE_DELTA);
        } else {
            $this->setName('nextsync:' . $fixed)->setDescription(match ($fixed) {
                HashService::MODE_DELTA => 'Hash new and changed photos and videos now (same as the background job)',
                HashService::MODE_INCREMENTAL => 'Hash only photos and videos that have never been hashed',
                default => 'Re-read every photo and video and correct any wrong hash',
            });
        }
        $this->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Only this user\'s own files')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show how many files each mode would process, change nothing')
            ->addOption('reset', null, InputOption::VALUE_NONE, 'Forget all stored hashes first (every file is hashed again and sent to phones as a change)')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Stop after this many files (0 = all)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $mode = $this->fixedMode() ?? strtolower((string)$input->getOption('mode'));
        if (!in_array($mode, HashService::MODES, true)) {
            $output->writeln('<error>--mode must be one of: ' . implode(', ', HashService::MODES) . '</error>');
            return self::INVALID;
        }
        $user = $input->getOption('user');
        if ($user !== null) {
            $u = $this->userManager->get((string)$user);
            if ($u === null) {
                $output->writeln('<error>No such user: ' . $user . '</error>');
                return self::INVALID;
            }
            $user = $u->getUID();
        }
        $scope = $user === null ? 'all users' : 'user ' . $user;

        if ($input->getOption('dry-run')) {
            $output->writeln('Files each mode would process (' . $scope . '):');
            foreach (HashService::MODES as $m) {
                $output->writeln(sprintf('  %-12s %d', $m, $this->hashes->countForRun($m, $user)));
            }
            return self::SUCCESS;
        }

        if ($input->getOption('reset')) {
            if ($user !== null) {
                $output->writeln('<error>--reset clears every user\'s hashes; use --mode=full with --user instead.</error>');
                return self::INVALID;
            }
            $this->hashes->reset();
            $output->writeln('Cleared stored hashes.');
        }
        if ($mode !== HashService::MODE_INCREMENTAL) {
            $removed = $this->hashes->cleanupOrphans(PHP_INT_MAX);
            if ($removed > 0) {
                $output->writeln("Removed $removed hashes of deleted files.");
            }
        }

        $limit = max(0, (int)$input->getOption('limit'));
        $total = $this->hashes->countForRun($mode, $user);
        if ($limit > 0) {
            $total = min($total, $limit);
        }
        if ($total === 0) {
            $output->writeln($mode === HashService::MODE_INCREMENTAL
                ? 'No new files to hash (' . $scope . ').'
                : 'Everything is already hashed (' . $scope . ').');
            return self::SUCCESS;
        }
        $output->writeln(sprintf('%s run, %s: %s', ucfirst($mode), $scope, self::files($total)));

        $started = microtime(true);
        $this->activity->start('occ-' . $mode);
        try {
            [$tally, $changed] = $this->hashFiles($output, $mode, $user, $total);
        } finally {
            $this->activity->finish();
        }
        $secs = max(0.001, microtime(true) - $started);
        $done = array_sum($tally);

        $output->writeln(sprintf('Done: %s in %s (%.1f files/s)', self::files($done), self::duration($secs), $done / $secs));
        foreach ($tally as $result => $n) {
            $output->writeln(sprintf('  %-10s %d', $result, $n));
        }
        if ($mode === HashService::MODE_FULL) {
            $output->writeln(sprintf('  %-10s %d  (stored hash was different and has been corrected)', 'corrected', $changed));
        }
        return self::SUCCESS;
    }

    /** @return array{0: array<string,int>, 1: int} result tally, hashes corrected */
    private function hashFiles(OutputInterface $output, string $mode, ?string $user, int $total): array {
        $tally = [];
        $changed = 0;
        $done = 0;
        $after = 0;
        $force = $mode === HashService::MODE_FULL;
        $progress = new ProgressBar($output, $total);
        $progress->start();
        while ($done < $total) {
            $ids = $this->hashes->fileIdsForRun($mode, $user, $after, min(500, $total - $done));
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                $before = $force ? $this->hashes->storedSha1($id) : '';
                $result = $this->hashes->hashFileId($id, $force);
                if ($force && $before !== '' && $result === HashService::HASHED && $this->hashes->storedSha1($id) !== $before) {
                    $changed++;
                }
                $tally[$result] = ($tally[$result] ?? 0) + 1;
                $after = $id;
                $done++;
                $progress->advance();
            }
        }
        $progress->finish();
        $output->writeln('');
        return [$tally, $changed];
    }

    private static function files(int $n): string {
        return $n . ($n === 1 ? ' file' : ' files');
    }

    private static function duration(float $s): string {
        if ($s < 60) {
            return round($s, 1) . 's';
        }
        return $s < 3600 ? intdiv((int)$s, 60) . 'm ' . ((int)$s % 60) . 's' : intdiv((int)$s, 3600) . 'h ' . intdiv((int)$s % 3600, 60) . 'm';
    }
}
