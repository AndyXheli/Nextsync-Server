<?php

declare(strict_types=1);

namespace OCA\NextSync\BackgroundJob;

use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\MediaIndexService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/** Builds one user's rows in the library table. Not queued any more (the library builds them when needed); kept so jobs queued by 1.21.0-beta.1 finish. */
class MediaRebuildJob extends QueuedJob {
    public function __construct(
        ITimeFactory $time,
        private MediaIndexService $index,
        private LibraryService $library,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $userId = (string)($argument['user'] ?? '');
        if ($userId === '') {
            return;
        }
        $storage = $this->library->homeStorage($userId);
        if ($storage === null) {
            $this->index->forgetUser($userId);
            return;
        }
        try {
            $this->index->rebuild($userId, $storage);
        } catch (\Throwable $e) {
            // Tried again the next time the library is opened.
            $this->logger->warning('NextSync: could not build the library table for ' . $userId . ': ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
