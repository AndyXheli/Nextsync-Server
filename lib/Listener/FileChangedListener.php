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
use OCP\IRequest;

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
        private IRequest $request,
    ) {
    }

    public function handle(Event $event): void {
        try {
            if ($event instanceof NodeDeletedEvent) {
                $this->hashes->delete((int)$event->getNode()->getId());
            } elseif ($event instanceof NodeWrittenEvent) {
                $this->recordUploadChecksum($event->getNode());
                $this->queue($event->getNode());
            } elseif ($event instanceof NodeCopiedEvent) {
                $this->queue($event->getTarget());
            }
        } catch (\Throwable $e) {
            // Never break a user's upload because of hashing; the backfill job will catch up.
        }
    }

    /**
     * Nextcloud fires this event before it saves the upload's OC-Checksum on the file, so read it
     * from the request (the PUT, or the MOVE that assembles a chunked upload).
     */
    private function recordUploadChecksum(Node $node): void {
        try {
            $header = (string)$this->request->getHeader('OC-Checksum');
        } catch (\Throwable $e) {
            return; // no HTTP request (cron, occ)
        }
        if ($header !== '' && preg_match('/SHA1:([0-9a-fA-F]{40})/i', $header, $m)) {
            $this->hashes->recordClaimed($node, strtolower($m[1]));
        }
    }

    private function queue(Node $node): void {
        if (!HashService::isUserMedia($node)) {
            return;
        }
        $this->jobList->add(HashFileJob::class, ['fileId' => (int)$node->getId()]);
    }
}
