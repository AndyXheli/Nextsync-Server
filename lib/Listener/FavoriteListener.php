<?php

declare(strict_types=1);

namespace OCA\NextSync\Listener;

use OCA\NextSync\Service\ChangeLogService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\NodeAddedToFavorite;
use OCP\Files\Events\NodeRemovedFromFavorite;
use Psr\Log\LoggerInterface;

/**
 * A star added or removed (web app heart, Files, a phone): record it as a change of that file, so
 * the phone apps see it in their next feed update (the feed's `favorite` field) instead of only
 * when they next read all favorites.
 */
class FavoriteListener implements IEventListener {
    public function __construct(
        private ChangeLogService $changes,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!($event instanceof NodeAddedToFavorite) && !($event instanceof NodeRemovedFromFavorite)) {
            return;
        }
        try {
            $this->changes->logCurrent([$event->getFileId()], [], false);
        } catch (\Throwable $e) {
            // Never break starring; the phones still read all favorites on their next refresh.
            $this->logger->warning('NextSync: favorite change of file ' . $event->getFileId() . ' not recorded: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
