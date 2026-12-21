<?php

declare(strict_types=1);

namespace OCA\NextSync\Listener;

use OCA\NextSync\Service\AlbumService;
use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\PeopleService;
use OCA\NextSync\Service\SmartAlbumService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * A user was deleted: remove their albums (and their shares of them), their place in albums
 * shared with them, their date/location edits and the faces kept as people's pictures.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
    public function __construct(
        private AlbumService $albums,
        private LibraryService $library,
        private PeopleService $people,
        private SmartAlbumService $smart,
    ) {
    }

    public function handle(Event $event): void {
        if (!($event instanceof UserDeletedEvent)) {
            return;
        }
        $uid = $event->getUser()->getUID();
        $this->albums->deleteUser($uid);
        $this->library->deleteUser($uid);
        $this->people->forgetUser($uid);
        $this->smart->deleteUser($uid);
    }
}
