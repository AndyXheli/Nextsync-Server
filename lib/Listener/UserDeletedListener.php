<?php

declare(strict_types=1);

namespace OCA\NextSync\Listener;

use OCA\NextSync\Service\AlbumService;
use OCA\NextSync\Service\LibraryService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * A user was deleted: remove their albums (and their shares of them), their place in albums
 * shared with them, and their date/location edits.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
    public function __construct(
        private AlbumService $albums,
        private LibraryService $library,
    ) {
    }

    public function handle(Event $event): void {
        if (!($event instanceof UserDeletedEvent)) {
            return;
        }
        $uid = $event->getUser()->getUID();
        $this->albums->deleteUser($uid);
        $this->library->deleteUser($uid);
    }
}
