<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\AlbumService;
use OCA\NextSync\Service\ChangeLogService;
use OCA\NextSync\Service\LibraryService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Once a day: drop media-feed change log entries older than the retention period (30 days), and
 * album entries and edits of files that no longer exist.
 */
class PruneChangesJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private ChangeLogService $changes,
        private AlbumService $albums,
        private LibraryService $library,
    ) {
        parent::__construct($time);
        $this->setInterval(86400);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
    }

    protected function run($argument): void {
        $this->changes->prune();
        $this->albums->cleanup();
        $this->library->cleanup();
    }
}
