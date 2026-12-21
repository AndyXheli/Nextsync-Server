<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\SmartAlbumService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Every 15 minutes: add newly uploaded photos taken at a smart album's places to the album.
 */
class SmartAlbumJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private SmartAlbumService $smart,
    ) {
        parent::__construct($time);
        $this->setInterval(900);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
    }

    protected function run($argument): void {
        $this->smart->fillAll();
    }
}
