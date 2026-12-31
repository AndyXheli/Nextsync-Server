<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\VideoTranscodeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;

/**
 * Makes smaller copies of 4K videos before anyone plays them (when an admin turned that on). ffmpeg runs by itself
 * and goes on after this job; the job only starts the next one, so other background jobs aren't held up for long.
 */
class VideoPrepareJob extends TimedJob {
    private const SECONDS = 60;

    public function __construct(
        ITimeFactory $time,
        private VideoTranscodeService $videos,
        private IAppConfig $appConfig,
    ) {
        parent::__construct($time);
        $this->setInterval(300);
        // With a maintenance window set in Nextcloud, new ones are only started inside it.
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        // Without system cron, jobs run inside someone's page load: don't wait there.
        $cron = $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'cron';
        $this->videos->prepare($cron ? self::SECONDS : 0);
    }
}
