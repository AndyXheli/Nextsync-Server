<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\VideoTranscodeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/** Once a day: keep the phones' video copies within their size budget (oldest-watched go first). */
class VideoCacheJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private VideoTranscodeService $videos,
    ) {
        parent::__construct($time);
        $this->setInterval(86400);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
    }

    protected function run($argument): void {
        $this->videos->trim();
    }
}
