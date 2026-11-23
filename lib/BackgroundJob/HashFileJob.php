<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\HashService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Hashes one file that was just uploaded, changed or copied. */
class HashFileJob extends QueuedJob {
    public function __construct(
        ITimeFactory $time,
        private HashService $hashes,
        private ActivityService $activity,
    ) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $fileId = (int)($argument['fileId'] ?? 0);
        if ($fileId > 0) {
            $this->activity->start('upload');
            try {
                $this->hashes->hashFileId($fileId);
            } finally {
                $this->activity->finish();
            }
        }
    }
}
