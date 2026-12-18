<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\LivePhotoTagService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Hashes one file that was just uploaded, changed or copied, and tags it if it's half of a Live Photo. */
/** Before 1.20.1-beta.5 every upload queued one of these; still run so leftovers finish. New uploads use HashQueueJob. */
class HashFileJob extends QueuedJob {
    public function __construct(
        ITimeFactory $time,
        private HashService $hashes,
        private ActivityService $activity,
        private LivePhotoTagService $livePhotos,
    ) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $fileId = (int)($argument['fileId'] ?? 0);
        if ($fileId > 0) {
            $this->activity->start('upload');
            try {
                $this->hashes->hashFileId($fileId);
                // A Live Photo's second half just arrived: tag the pair in Nextcloud.
                $this->livePhotos->tagFile($fileId);
            } finally {
                $this->activity->finish();
            }
        }
    }
}
