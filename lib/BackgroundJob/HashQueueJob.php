<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\HashQueue;
use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\LivePhotoTagService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Fingerprints newly uploaded, copied or restored photos and videos from the queue, in batches,
 * for up to a minute per cron run. Schedules itself again while files are left.
 */
class HashQueueJob extends QueuedJob {
    private const SECONDS = 60;
    private const BATCH = 50;

    public function __construct(
        ITimeFactory $time,
        private HashQueue $queue,
        private HashService $hashes,
        private ActivityService $activity,
        private LivePhotoTagService $livePhotos,
        private IJobList $jobList,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $start = time();
        $this->activity->start('upload');
        try {
            while (time() - $start < self::SECONDS) {
                $ids = $this->queue->next(self::BATCH);
                if ($ids === []) {
                    return;
                }
                foreach ($ids as $id) {
                    try {
                        $this->hashes->hashFileId($id);
                        // A Live Photo's second half just arrived: tag the pair in Nextcloud.
                        $this->livePhotos->tagFile($id);
                    } catch (\Throwable $e) {
                        // The backfill job tries again later.
                        $this->logger->info('NextSync: could not fingerprint file ' . $id . ': ' . $e->getMessage(), ['app' => 'nextsync']);
                    }
                    $this->queue->remove([$id]);
                    if (time() - $start >= self::SECONDS) {
                        break;
                    }
                }
            }
            // Time's up with files left: carry on in the next cron run.
            if ($this->queue->next(1) !== []) {
                $this->jobList->add(self::class);
            }
        } finally {
            $this->activity->finish();
        }
    }
}
