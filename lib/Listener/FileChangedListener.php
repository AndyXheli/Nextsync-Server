<?php

declare(strict_types=1);

namespace OCA\NextSync\Listener;

use OCA\NextSync\BackgroundJob\HashFileJob;
use OCA\NextSync\Service\HashService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Node;

/**
 * New or changed photo/video -> queue a hash job (never hash inside the upload request).
 * Deleted file -> drop its hash.
 *
 * @template-implements IEventListener<Event>
 */
class FileChangedListener implements IEventListener {
    public function __construct(
        private IJobList $jobList,
        private HashService $hashes,
    ) {
    }

    public function handle(Event $event): void {
        try {
            if ($event instanceof NodeDeletedEvent) {
                $this->hashes->delete((int)$event->getNode()->getId());
            } elseif ($event instanceof NodeWrittenEvent) {
                $this->queue($event->getNode());
            } elseif ($event instanceof NodeCopiedEvent) {
                $this->queue($event->getTarget());
            }
        } catch (\Throwable $e) {
            // Never break a user's upload because of hashing; the backfill job will catch up.
        }
    }

    private function queue(Node $node): void {
        if (!HashService::isUserMedia($node)) {
            return;
        }
        $this->jobList->add(HashFileJob::class, ['fileId' => (int)$node->getId()]);
    }
}
