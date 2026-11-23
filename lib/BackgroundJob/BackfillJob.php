<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\HashService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Every 5 minutes, hash up to ~2 minutes' worth of photos/videos that have no hash yet or
 * changed outside Nextcloud (picked up by files:scan). Catches up the existing library
 * over time; run `occ nextsync:hash` to do it all at once.
 */
class BackfillJob extends TimedJob {
    private const BATCH = 200;
    private const TIME_BUDGET = 120;

    public function __construct(
        ITimeFactory $time,
        private HashService $hashes,
        private ActivityService $activity,
    ) {
        parent::__construct($time);
        $this->setInterval(300);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        if ($this->hashes->pendingFileIds(1) === []) {
            $this->hashes->cleanupOrphans();
            $this->activity->recordIdle('background', 'Nothing waiting');
            return;
        }
        $this->activity->start('background');
        try {
            $this->work();
        } finally {
            $this->activity->finish();
        }
    }

    private function work(): void {
        $start = time();
        $this->hashes->cleanupOrphans();
        while (time() - $start < self::TIME_BUDGET) {
            $ids = $this->hashes->pendingFileIds(self::BATCH);
            if ($ids === []) {
                return;
            }
            foreach ($ids as $id) {
                $this->hashes->hashFileId($id);
                if (time() - $start >= self::TIME_BUDGET) {
                    return;
                }
            }
        }
    }
}
