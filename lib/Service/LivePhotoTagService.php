<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Tags Live Photo pairs in Nextcloud itself, so Files and Photos on the web show a photo and its
 * video as one item. A pair is the same as in the media feed (LivePhotoService: same folder, same
 * base name). The tag is Nextcloud's own files metadata key "files-live-photo" on both files, set
 * to the other file's id — the same value Nextcloud's own phone apps write with PROPPATCH.
 *
 * Only the users' own photos/videos (files in our hash table) are tagged. A file that already has
 * a tag is left alone, so a pairing made by another app is never overwritten.
 */
class LivePhotoTagService {
    public const KEY = 'files-live-photo';
    /** appconfig: hash table fileid the one-time pass has reached, or -1 when done. */
    public const BACKFILL_KEY = 'livephoto_backfill_after';
    private const BATCH = 1000;

    public function __construct(
        private IFilesMetadataManager $metadata,
        private IDBConnection $db,
        private IAppConfig $config,
        private LivePhotoService $pairs,
        private LoggerInterface $logger,
    ) {
    }

    /** Tags the pair this photo/video belongs to, if it has one. Called after a file is hashed. */
    public function tagFile(int $fileId): int {
        return $this->tagRows($this->rows($fileId, $fileId, 1));
    }

    /** One-time pass still to do? */
    public function backfillPending(): bool {
        return $this->config->getValueInt('nextsync', self::BACKFILL_KEY, -1) >= 0;
    }

    /**
     * One-time pass after the upgrade: every pair already on the server is tagged. Runs in
     * batches; resumes where it left off.
     * @return int pairs tagged
     */
    public function backfill(int $seconds): int {
        $start = time();
        $tagged = 0;
        while ($this->backfillPending() && time() - $start < $seconds) {
            $after = $this->config->getValueInt('nextsync', self::BACKFILL_KEY, -1);
            $rows = $this->rows($after + 1, null, self::BATCH);
            if ($rows === []) {
                $this->config->setValueInt('nextsync', self::BACKFILL_KEY, -1);
                break;
            }
            $tagged += $this->tagRows($rows);
            $this->config->setValueInt('nextsync', self::BACKFILL_KEY, (int)end($rows)['fileid']);
        }
        return $tagged;
    }

    /**
     * Hashed photos/videos with fileid from $from (to $to when given), oldest id first.
     * @return list<array{fileid:int|string, parent:int|string, name:string, mimetype:string}>
     */
    private function rows(int $from, ?int $to, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'f.parent', 'f.name', 'm.mimetype')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->gte('h.fileid', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))   // hashed: a user's own photo/video
            ->andWhere($qb->expr()->orX(
                $qb->expr()->like('m.mimetype', $qb->createNamedParameter('image/%')),
                $qb->expr()->like('m.mimetype', $qb->createNamedParameter('video/%')),
            ))
            ->orderBy('h.fileid', 'ASC')
            ->setMaxResults($limit);
        if ($to !== null) {
            $qb->andWhere($qb->expr()->lte('h.fileid', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
        }
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    /** @param list<array{fileid:int|string, parent:int|string, name:string, mimetype:string}> $rows */
    private function tagRows(array $rows): int {
        if ($rows === []) {
            return 0;
        }
        $peers = $this->pairs->peers($rows);
        $mine = [];
        foreach ($rows as $r) {
            $mine[(int)$r['fileid']] = true;
        }
        $tagged = 0;
        $done = [];
        foreach ($peers as $id => $peer) {
            // Each pair once, and only pairs that involve the files asked about.
            if (isset($done[$id]) || (!isset($mine[$id]) && !isset($mine[$peer]))) {
                continue;
            }
            $done[$id] = $done[$peer] = true;
            $a = $this->tag($id, $peer);
            $b = $this->tag($peer, $id);
            if ($a || $b) {
                $tagged++;
            }
        }
        return $tagged;
    }

    /** Sets $fileId's tag to $peer unless it already has one. True when it was written. */
    private function tag(int $fileId, int $peer): bool {
        try {
            try {
                $meta = $this->metadata->getMetadata($fileId);
            } catch (FilesMetadataNotFoundException $e) {
                // Nextcloud hasn't made metadata for this file yet: have it do so now.
                $meta = $this->metadata->getMetadata($fileId, true);
            }
            if ($meta->hasKey(self::KEY) && trim($meta->getString(self::KEY)) !== '') {
                return false;
            }
            $meta->setString(self::KEY, (string)$peer);
            $this->metadata->saveMetadata($meta);
            return true;
        } catch (\Throwable $e) {
            $this->logger->info('NextSync: could not tag Live Photo ' . $fileId . ': ' . $e->getMessage(), ['app' => 'nextsync']);
            return false;
        }
    }
}
