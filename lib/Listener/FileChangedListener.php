<?php

declare(strict_types=1);

namespace OCA\NextSync\Listener;

use OCA\NextSync\Service\ChangeLogService;
use OCA\NextSync\Service\HashQueue;
use OCA\NextSync\Service\HashService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Photo/video added or changed -> queue a hash job (never hash inside the upload request)
 *                                  and log it for the media feed.
 * Moved/renamed (file or folder) -> log the new path of every photo/video in it.
 * Deleted (file or folder)       -> tombstone every photo/video in it; drop its hash.
 * Restored from the trash        -> log every photo/video in it again and queue hashing.
 *
 * @template-implements IEventListener<Event>
 */
class FileChangedListener implements IEventListener {
    /**
     * What was at a path just before a delete/move, so the "after" event can log it.
     * Static: the listener may be constructed more than once per request.
     * @var array<string, array<int, array{owner:string, path:?string}>>
     */
    private static array $pendingDeletes = [];
    /** @var array<string, array<int, array{owner:string, path:?string}>> */
    private static array $pendingMoves = [];

    public function __construct(
        private HashQueue $queue,
        private HashService $hashes,
        private ChangeLogService $changes,
        private IRequest $request,
        private LoggerInterface $logger,
        private IRootFolder $rootFolder,
    ) {
    }

    public function handle(Event $event): void {
        try {
            if ($event instanceof BeforeNodeDeletedEvent) {
                self::$pendingDeletes[$event->getNode()->getPath()] = $this->changes->mediaAt((int)$event->getNode()->getId());
            } elseif ($event instanceof NodeDeletedEvent) {
                $this->deleted($event->getNode());
            } elseif ($event instanceof BeforeNodeRenamedEvent) {
                self::$pendingMoves[$event->getSource()->getPath()] = $this->changes->mediaAt((int)$event->getSource()->getId());
            } elseif ($event instanceof NodeRenamedEvent) {
                $before = self::$pendingMoves[$event->getSource()->getPath()] ?? [];
                unset(self::$pendingMoves[$event->getSource()->getPath()]);
                $this->changes->logMove($before, (int)$event->getTarget()->getId());
            } elseif ($event instanceof NodeWrittenEvent) {
                $this->recordUploadChecksum($event->getNode());
                $this->queue($event->getNode());
                // logCurrent only logs photos/videos in their owner's own folder.
                $this->changes->logCurrent([(int)$event->getNode()->getId()]);
            } elseif ($event instanceof \OCA\Files_Trashbin\Events\NodeRestoredEvent) {
                // Photos come back with their old file ids; hash rows were dropped on delete.
                // Nextcloud can pass a stale "non-existing" target, so look it up again by path.
                $target = $this->rootFolder->get($event->getTarget()->getPath());
                $restored = array_keys($this->changes->mediaAt((int)$target->getId()));
                // Fingerprint restored photos right away (before the phones hear about them), so a phone
                // that had the photo in "deleted on Nextcloud" sees it's back at once instead of after
                // the next background run. Big videos, and anything past a few seconds, wait in the queue.
                $later = $this->hashNow($restored);
                $this->changes->logCurrent($restored);
                $this->queue->add($later);
            } elseif ($event instanceof NodeCopiedEvent) {
                $this->queue($event->getTarget());
                $this->changes->logCurrent(array_keys($this->changes->mediaAt((int)$event->getTarget()->getId())));
            }
        } catch (\Throwable $e) {
            // Never break a user's file operation; the backfill job catches up on hashes.
            $this->logger->info('NextSync: file event not recorded: ' . $e->getMessage(), ['app' => 'nextsync']);
        }
    }

    private function deleted(Node $node): void {
        $path = $node->getPath();
        $before = self::$pendingDeletes[$path] ?? null;
        unset(self::$pendingDeletes[$path]);
        if ($before === null) {
            // No "before" event seen: fall back to what the hash table knows about this one file.
            $id = (int)$node->getId();
            $owner = $this->hashes->ownerOf($id);
            $before = $owner === null ? [] : [$id => ['owner' => $owner, 'path' => null]];
        }
        foreach ($before as $id => $info) {
            $this->changes->logDelete($info['owner'], $id, $info['path']);
            $this->hashes->delete($id);
        }
        $this->hashes->delete((int)$node->getId());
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

    /**
     * Queue hashing for a photo/video in its owner's own folder. Checked by file id, not by the
     * node: an upload into a folder shared with you arrives through the share, but the file is
     * the owner's and is hashed as theirs.
     */
    /** Small files only, and at most ~5 s in all. @param int[] $fileIds @return int[] the ones left for the queue */
    private function hashNow(array $fileIds): array {
        $later = [];
        $until = microtime(true) + 5;
        foreach ($fileIds as $id) {
            if (microtime(true) > $until) {
                $later[] = $id;
                continue;
            }
            try {
                $node = $this->rootFolder->getFirstNodeById((int)$id);
                if (!($node instanceof \OCP\Files\File) || $node->getSize() > 64 * 1024 * 1024) {
                    $later[] = $id;
                    continue;
                }
                $this->hashes->hashFileId((int)$id);
            } catch (\Throwable $e) {
                $later[] = $id;
            }
        }
        return $later;
    }

    private function queue(Node $node): void {
        if (!($node instanceof \OCP\Files\File) || !HashService::isMedia($node->getMimetype())) {
            return;
        }
        $id = (int)$node->getId();
        $where = $this->changes->describe([$id])[$id] ?? null;
        if ($where === null || $where['owner'] === '' || $where['path'] === null) {
            return; // external storage, group folder, trash...: not handled
        }
        $this->queue->add([$id]);
    }
}
