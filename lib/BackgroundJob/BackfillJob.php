<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\BlurhashService;
use OCA\NextSync\Service\FullCheckService;
use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\LivePhotoTagService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Every 5 minutes, hash up to ~2 minutes' worth of photos/videos that have no hash yet or
 * changed outside Nextcloud (picked up by files:scan). Catches up the existing library
 * over time; run `occ nextsync:delta` to do it all at once. Files of a user whose phone is
 * waiting on its first index (GET /api/v1/index) are hashed first.
 */
class BackfillJob extends TimedJob {
    private const BATCH = 200;
    private const TIME_BUDGET = 120;

    public function __construct(
        ITimeFactory $time,
        private HashService $hashes,
        private ActivityService $activity,
        private FullCheckService $fullCheck,
        private BlurhashService $blurhash,
        private LivePhotoTagService $livePhotos,
    ) {
        parent::__construct($time);
        $this->setInterval(300);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $start = time();
        // One-time pass after the 1.13.0 upgrade: existing images' blurhashes go to the phones.
        if ($this->blurhash->backfillPending()) {
            $this->blurhash->backfill(30);
        }
        // One-time pass after the 1.15.0 upgrade: Live Photo pairs already on the server get tagged.
        if ($this->livePhotos->backfillPending()) {
            $this->livePhotos->backfill(30);
        }
        if ($this->hashes->pendingFileIds(1) === []) {
            $this->hashes->cleanupOrphans();
            if (!$this->fullCheck->state()['active']) {
                $this->activity->recordIdle('background', 'Nothing waiting');
                return;
            }
        } else {
            $this->activity->start('background');
            try {
                $this->work();
            } finally {
                $this->activity->finish();
            }
        }
        // A "Check everything" started on the admin page carries on here if the page was closed.
        $left = self::TIME_BUDGET - (time() - $start);
        if ($left > 5 && $this->fullCheck->state()['active']) {
            $this->fullCheck->runFor($left, 'background-full');
        }
    }

    private function work(): void {
        $start = time();
        $this->hashes->cleanupOrphans();
        while (time() - $start < self::TIME_BUDGET) {
            // Users waiting on their first index go first.
            $ids = $this->hashes->nextBatch(self::BATCH);
            if ($ids === []) {
                return;
            }
            foreach ($ids as $id) {
                $this->hashes->hashFileId($id);
                $this->livePhotos->tagFile($id);
                if (time() - $start >= self::TIME_BUDGET) {
                    return;
                }
            }
        }
    }
}
