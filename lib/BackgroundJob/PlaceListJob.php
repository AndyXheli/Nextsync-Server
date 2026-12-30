<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\PlaceListService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Once a day: if the admin turned on automatic place list updates and the list is older than
 * PlaceListService::STALE_DAYS, download the latest GeoNames list. Off by default; nothing is
 * downloaded otherwise.
 */
class PlaceListJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private PlaceListService $places,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(86400);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
    }

    protected function run($argument): void {
        $done = $this->places->updateIfStale();
        if ($done === true) {
            $this->logger->info('NextSync: place list updated automatically (' . $this->places->info()['count'] . ' towns)');
        } elseif ($done === false) {
            $this->logger->warning('NextSync: automatic place list update failed: ' . $this->places->info()['autoError']);
        }
    }
}
