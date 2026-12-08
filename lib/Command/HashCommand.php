<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\BlurhashService;
use OCA\NextSync\Service\FullCheckService;
use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\LivePhotoTagService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared code for occ nextsync:delta and occ nextsync:full (not a command of its own).
 *
 *   delta  new, changed, unconfirmed and EXIF-not-read files; same as the background job
 *   full   re-read every photo and video and correct anything that differs
 *   --user=<uid>  only that user's own files
 *   --dry-run     show what each mode would process, change nothing
 */
abstract class HashCommand extends Command {
    public function __construct(
        private HashService $hashes,
        private ActivityService $activity,
        private IUserManager $userManager,
        private BlurhashService $blurhash,
        private FullCheckService $fullCheck,
        private LivePhotoTagService $livePhotos,
    ) {
        parent::__construct();
    }

    /** The mode this command runs: HashService::MODE_DELTA or MODE_FULL. */
    abstract protected function mode(): string;

    protected function configure(): void {
        $mode = $this->mode();
        $this->setName('nextsync:' . $mode)->setDescription($mode === HashService::MODE_DELTA
            ? 'Hash new and changed photos and videos now (same as the background job)'
            : 'Re-read every photo and video and correct any wrong hash');
        $this->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Only this user\'s own files')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show how many files each mode would process, change nothing')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Stop after this many files (0 = all)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $mode = $this->mode();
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

        if ($this->blurhash->backfillPending()) {
            $output->writeln('One-time blurhash pass (sends existing images\' blurhash to phones)...');
            $sent = $this->blurhash->backfill(PHP_INT_MAX);
            $output->writeln("Blurhash: $sent images sent as changes.");
        }
        if ($this->livePhotos->backfillPending()) {
            $output->writeln('One-time Live Photo pass (tags existing pairs so Nextcloud shows them as one)...');
            $tagged = $this->livePhotos->backfill(PHP_INT_MAX);
            $output->writeln("Live Photos: $tagged pairs tagged.");
        }
        $removed = $this->hashes->cleanupOrphans(PHP_INT_MAX);
        if ($removed > 0) {
            $output->writeln("Removed $removed hashes of deleted files.");
        }

        $limit = max(0, (int)$input->getOption('limit'));
        // A full run of everyone is the same work as the admin page's "Check everything": drive
        // that check (resume where it is), so the page shows this run and ends up finished.
        $check = null;
        $after = 0;
        if ($mode === HashService::MODE_FULL && $user === null && $limit === 0) {
            $check = $this->fullCheck->resumeOrStart();
            $after = (int)$check['after'];
            if ($after > 0) {
                $output->writeln(sprintf('Continuing the check started on the admin page (%s of %s already checked).',
                    number_format((int)$check['done']), number_format((int)$check['total'])));
            }
        }
        $total = $after > 0
            ? max(0, (int)$check['total'] - (int)$check['done'])
            : $this->hashes->countForRun($mode, $user);
        if ($limit > 0) {
            $total = min($total, $limit);
        }
        if ($total === 0) {
            if ($check !== null) {
                $check['active'] = false;
                $check['finished'] = time();
                $this->fullCheck->update($check);
            }
            $output->writeln('Everything is already hashed (' . $scope . ').');
            return self::SUCCESS;
        }
        $output->writeln(sprintf('%s run, %s: %s', ucfirst($mode), $scope, self::files($total)));

        $started = microtime(true);
        $this->activity->start('occ-' . $mode);
        try {
            [$tally, $changed] = $this->hashFiles($output, $mode, $user, $total, $after, $check);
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
    private function hashFiles(OutputInterface $output, string $mode, ?string $user, int $total, int $after = 0, ?array $check = null): array {
        $tally = [];
        $changed = 0;
        $done = 0;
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
                if ($check !== null) {
                    $check['after'] = $id;
                    $check['done']++;
                    $check['corrected'] = (int)$check['corrected'] + ($force && $before !== '' && $result === HashService::HASHED && $this->hashes->storedSha1($id) !== $before ? 1 : 0);
                }
            }
            if ($check !== null) {
                $this->fullCheck->update($check); // keep the page's place after every batch
            }
        }
        if ($check !== null) {
            // Reached the end: the page's check is finished.
            if ($this->hashes->fileIdsForRun($mode, null, $after, 1) === []) {
                $check['active'] = false;
                $check['finished'] = time();
            }
            $this->fullCheck->update($check);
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
