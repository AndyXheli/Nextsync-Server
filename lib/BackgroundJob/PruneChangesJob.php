<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\ChangeLogService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/** Once a day: drop media-feed change log entries older than the retention period (30 days). */
class PruneChangesJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private ChangeLogService $changes,
    ) {
        parent::__construct($time);
        $this->setInterval(86400);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
    }

    protected function run($argument): void {
        $this->changes->prune();
    }
}
