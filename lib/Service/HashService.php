<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Server-side equivalent of Immich's hash job: SHA-1 of every photo/video, stored once,
 * refreshed when the file's mtime or size changes.
 */
class HashService {
    public const TABLE = 'nextsync_hash';
    /** Max hashes the phone may send in one /check call. */
    public const CHECK_MAX = 5000;

    /** Storage-internal paths that are never user media (trash, versions, previews, chunk uploads...). */
    private const SKIP_PREFIXES = ['appdata_', 'files_trashbin/', 'files_versions/', 'uploads/', 'cache/', 'thumbnails/', 'files_encryption/'];

    public const HASHED = 'hashed';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED = 'skipped';
    public const MISSING = 'missing';
    public const FAILED = 'failed';

    public function __construct(
        private IDBConnection $db,
        private IRootFolder $rootFolder,
        private IUserMountCache $mountCache,
        private ITimeFactory $time,
        private LoggerInterface $logger,
        private ActivityService $activity,
        private ChangeLogService $changes,
    ) {
    }

    /** Owner recorded with this file's hash, or null if we have no row. */
    public function ownerOf(int $fileId): ?string {
        $row = $this->row($fileId);
        return $row === null || $row['user_id'] === '' ? null : $row['user_id'];
    }

    public static function isMedia(string $mime): bool {
        return str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/');
    }

    /** True for a photo/video in someone's files - not a preview, trash item, version or upload chunk. */
    public static function isUserMedia(Node $node): bool {
        if (!($node instanceof File) || !self::isMedia($node->getMimetype())) {
            return false;
        }
        $internal = $node->getInternalPath();
        foreach (self::SKIP_PREFIXES as $prefix) {
            if (str_starts_with($internal, $prefix)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The user a storage belongs to: "home::alice" or "object::user:alice" -> "alice".
     * Anything else (group folders, external storage) has no single owner -> ''.
     * Hashes are kept per owner and are never matched across users.
     */
    public static function ownerFromStorageId(string $storageId): string {
        if (preg_match('/^(?:home::|object::user:)(.+)$/', $storageId, $m)) {
            return $m[1];
        }
        return '';
    }

    private function ownerOfFileId(int $fileId): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('s.id')->from('filecache', 'f')
            ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->eq('f.fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        $id = $qb->executeQuery()->fetchOne();
        return $id === false ? '' : self::ownerFromStorageId((string)$id);
    }

    /**
     * Find a file by id without a signed-in user (background jobs, occ): go through the
     * folder of a user who has it mounted.
     */
    private function resolve(int $fileId): ?Node {
        foreach ($this->mountCache->getMountsForFileId($fileId) as $mount) {
            try {
                $node = $this->rootFolder->getUserFolder($mount->getUser()->getUID())->getFirstNodeById($fileId);
                if ($node !== null) {
                    return $node;
                }
            } catch (\Throwable $e) {
            }
        }
        try {
            return $this->rootFolder->getFirstNodeById($fileId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * File ids of photos/videos that have no hash yet, or whose mtime/size changed since hashing.
     * @return int[]
     */
    public function pendingFileIds(int $limit): array {
        $qb = $this->pendingQuery();
        $qb->select('f.fileid')->orderBy('f.fileid', 'DESC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        $ids = [];
        while (($row = $result->fetch()) !== false) {
            $ids[] = (int)$row['fileid'];
        }
        $result->closeCursor();
        return $ids;
    }

    public function pendingCount(): int {
        $qb = $this->pendingQuery();
        $qb->select($qb->func()->count('f.fileid', 'n'));
        $result = $qb->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    /**
     * hashed = verified by the server; unverified = taken from an upload's OC-Checksum and
     * usable right away, waiting for the server to confirm it.
     * @return array{hashed:int, failed:int, unverified:int}
     */
    public function counts(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from(self::TABLE)
            ->where($qb->expr()->neq('sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->eq('verified', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        $hashed = (int)$qb->executeQuery()->fetchOne();

        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from(self::TABLE)
            ->where($qb->expr()->eq('verified', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        $unverified = (int)$qb->executeQuery()->fetchOne();

        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from(self::TABLE)
            ->where($qb->expr()->eq('sha1', $qb->createNamedParameter('')));
        $failed = (int)$qb->executeQuery()->fetchOne();

        return ['hashed' => $hashed, 'failed' => $failed, 'unverified' => $unverified];
    }

    private function pendingQuery(): IQueryBuilder {
        $qb = $this->db->getQueryBuilder();
        $qb->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->leftJoin('f', self::TABLE, 'h', $qb->expr()->eq('h.fileid', 'f.fileid'))
            ->where($qb->expr()->orX(
                $qb->expr()->like('m.mimetype', $qb->createNamedParameter('image/%')),
                $qb->expr()->like('m.mimetype', $qb->createNamedParameter('video/%')),
            ))
            ->andWhere($qb->expr()->gt('f.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('h.fileid'),
                $qb->expr()->eq('h.verified', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
                $qb->expr()->neq('h.mtime', 'f.mtime'),
                $qb->expr()->neq('h.size', 'f.size'),
            ));
        // Not escaped on purpose: SQLite has no default LIKE escape character, and '_' matching
        // any one character can't wrongly exclude a user's photo (those live under files/).
        foreach (self::SKIP_PREFIXES as $prefix) {
            $qb->andWhere($qb->expr()->notLike('f.path', $qb->createNamedParameter($prefix . '%')));
        }
        return $qb;
    }

    /**
     * Hash one file by id. Always leaves a row behind (empty sha1 on failure) so a broken
     * file isn't retried until it changes.
     */
    public function hashFileId(int $fileId, bool $force = false): string {
        $node = $this->resolve($fileId);
        if ($node === null) {
            $this->storeCacheMeta($fileId, '');
            return self::MISSING;
        }
        $result = $this->hashNode($node, $force);
        if ($result === self::SKIPPED) {
            // Not user media (e.g. a preview): park it so the backfill doesn't pick it up again.
            $this->storeCacheMeta($fileId, '');
        }
        return $result;
    }

    public function hashNode(Node $node, bool $force = false): string {
        if (!($node instanceof File) || !self::isUserMedia($node)) {
            return self::SKIPPED;
        }
        $fileId = (int)$node->getId();
        $mtime = (int)$node->getMTime();
        $size = (int)$node->getSize();
        $owner = self::ownerFromStorageId((string)$node->getStorage()->getId());

        $row = null;
        if (!$force) {
            $row = $this->row($fileId);
            if ($row !== null && $row['verified'] && (int)$row['mtime'] === $mtime && (int)$row['size'] === $size) {
                if ($row['user_id'] !== $owner) {
                    $this->store($fileId, $row['sha1'], $mtime, $size, $owner);
                }
                if ($row['sha1'] !== '') {
                    $this->writeChecksum($node, $row['sha1']);
                }
                return self::UNCHANGED;
            }
        }

        try {
            $stream = $node->fopen('r');
            if ($stream === false) {
                throw new \RuntimeException('could not open file');
            }
            $ctx = hash_init('sha1');
            hash_update_stream($ctx, $stream);
            fclose($stream);
            $sha1 = hash_final($ctx);
        } catch (\Throwable $e) {
            $this->logger->info('NextSync: could not hash file ' . $fileId . ': ' . $e->getMessage(), ['app' => 'nextsync']);
            $this->store($fileId, '', $mtime, $size, $owner);
            $this->activity->tick($node->getPath(), 0, false);
            return self::FAILED;
        }

        $claimed = $row ?? $this->row($fileId);
        if ($claimed !== null && !$claimed['verified'] && $claimed['sha1'] !== '' && $claimed['sha1'] !== $sha1) {
            $this->logger->warning('NextSync: upload checksum for file ' . $fileId . ' did not match its content; corrected', ['app' => 'nextsync']);
        }
        $this->store($fileId, $sha1, $mtime, $size, $owner);
        $this->activity->tick($node->getPath(), $size, true);
        $this->writeChecksum($node, $sha1);
        return self::HASHED;
    }

    /**
     * An upload arrived with "OC-Checksum: SHA1:<hex>" (NextSync sends this). Store that fingerprint
     * right away so the bulk check finds the file the moment it lands; the queued job then reads
     * the file and confirms (or corrects) it.
     */
    public function recordClaimed(Node $node, string $sha1): void {
        if (!($node instanceof File) || !self::isUserMedia($node) || preg_match('/^[0-9a-f]{40}$/', $sha1) !== 1) {
            return;
        }
        $row = $this->row((int)$node->getId());
        if ($row !== null && $row['verified'] && $row['sha1'] === $sha1
            && (int)$row['mtime'] === (int)$node->getMTime() && (int)$row['size'] === (int)$node->getSize()) {
            return; // already verified with this exact content
        }
        $this->store((int)$node->getId(), $sha1, (int)$node->getMTime(), (int)$node->getSize(),
            self::ownerFromStorageId((string)$node->getStorage()->getId()), false);
    }

    /**
     * Put the hash in Nextcloud's own checksum field so WebDAV reports it as oc:checksums.
     * Leaves the field alone if it already holds the right SHA1.
     */
    private function writeChecksum(File $node, string $sha1): void {
        try {
            $current = (string)$node->getChecksum();
            if (preg_match('/SHA1:([0-9a-fA-F]{40})/', $current, $m) && strtolower($m[1]) === $sha1) {
                return;
            }
            $node->getStorage()->getCache()->update($node->getId(), ['checksum' => 'SHA1:' . $sha1]);
        } catch (\Throwable $e) {
            $this->logger->info('NextSync: could not write checksum for ' . $node->getId() . ': ' . $e->getMessage(), ['app' => 'nextsync']);
        }
    }

    /** Record an unreachable file using the filecache's own mtime/size, so it isn't retried until it changes. */
    private function storeCacheMeta(int $fileId, string $sha1): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('mtime', 'size')->from('filecache')
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        $row = $qb->executeQuery()->fetch();
        if ($row === false) {
            $this->delete($fileId);
            return;
        }
        $this->store($fileId, $sha1, (int)$row['mtime'], (int)$row['size'], $this->ownerOfFileId($fileId));
    }

    private function row(int $fileId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('sha1', 'mtime', 'size', 'user_id', 'verified')->from(self::TABLE)
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }
        $row['sha1'] = (string)($row['sha1'] ?? '');
        $row['user_id'] = (string)($row['user_id'] ?? '');
        $row['verified'] = (int)($row['verified'] ?? 1) === 1;
        return $row;
    }

    private function store(int $fileId, string $sha1, int $mtime, int $size, string $userId, bool $verified = true): void {
        $previous = $this->row($fileId);
        $this->db->beginTransaction();
        try {
            $this->delete($fileId);
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::TABLE)->values([
                'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
                'sha1' => $qb->createNamedParameter($sha1),
                'user_id' => $qb->createNamedParameter($userId),
                'mtime' => $qb->createNamedParameter($mtime, IQueryBuilder::PARAM_INT),
                'size' => $qb->createNamedParameter($size, IQueryBuilder::PARAM_INT),
                'hashed_at' => $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
                'verified' => $qb->createNamedParameter($verified ? 1 : 0, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        // The media feed sends sha1 as a change once it arrives or is corrected.
        if ($sha1 !== '' && ($previous === null || $previous['sha1'] !== $sha1)) {
            try {
                $this->changes->logCurrent([$fileId]);
            } catch (\Throwable $e) {
                $this->logger->info('NextSync: change not logged for ' . $fileId . ': ' . $e->getMessage(), ['app' => 'nextsync']);
            }
        }
    }

    /**
     * Hash pending files for up to $seconds. Used by the admin page's "Hash now" button.
     * @return array<string,int> result => count
     */
    public function runFor(int $seconds, int $batch = 100): array {
        $start = time();
        $tally = [];
        $this->activity->start('admin');
        try {
            $this->runLoop($start, $seconds, $batch, $tally);
        } finally {
            $this->activity->finish();
        }
        return $tally;
    }

    private function runLoop(int $start, int $seconds, int $batch, array &$tally): void {
        while (time() - $start < $seconds) {
            $ids = $this->pendingFileIds($batch);
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                $r = $this->hashFileId($id);
                $tally[$r] = ($tally[$r] ?? 0) + 1;
                if (time() - $start >= $seconds) {
                    break 2;
                }
            }
        }
    }

    /** Most recent hash time, or 0. */
    public function lastHashedAt(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('hashed_at'))->from(self::TABLE);
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * Files that could not be hashed, for the admin page.
     * @return list<array{fileId:int, path:string, size:int}>
     */
    public function failedFiles(int $limit = 50): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'f.path', 'f.size')->from(self::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->where($qb->expr()->eq('h.sha1', $qb->createNamedParameter('')))
            ->orderBy('h.hashed_at', 'DESC')
            ->setMaxResults($limit);
        $result = $qb->executeQuery();
        $out = [];
        while (($row = $result->fetch()) !== false) {
            $out[] = ['fileId' => (int)$row['fileid'], 'path' => (string)$row['path'], 'size' => (int)$row['size']];
        }
        $result->closeCursor();
        return $out;
    }

    /** Forget failed rows so they're retried. Returns how many. */
    public function retryFailed(): int {
        $qb = $this->db->getQueryBuilder();
        return $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('sha1', $qb->createNamedParameter('')))
            ->executeStatement();
    }

    public function delete(int $fileId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    public function reset(): void {
        $this->db->getQueryBuilder()->delete(self::TABLE)->executeStatement();
    }

    /** Drop rows for files that no longer exist in the file cache. Returns how many were removed. */
    public function cleanupOrphans(int $limit = 1000): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'h.user_id')->from(self::TABLE, 'h')
            ->leftJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->where($qb->expr()->isNull('f.fileid'))
            ->setMaxResults($limit);
        $result = $qb->executeQuery();
        $ids = [];
        $owners = [];
        while (($row = $result->fetch()) !== false) {
            $ids[] = (int)$row['fileid'];
            $owners[(int)$row['fileid']] = (string)$row['user_id'];
        }
        $result->closeCursor();
        // Gone without a delete event (removed outside Nextcloud, then files:scan): tombstone it.
        foreach ($owners as $id => $owner) {
            try {
                $this->changes->logDelete($owner, $id, null);
            } catch (\Throwable $e) {
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $del = $this->db->getQueryBuilder();
            $del->delete(self::TABLE)
                ->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        return count($ids);
    }

    /**
     * Which of these hashes does THIS user already have in their own files?
     * Like Immich's bulk-upload-check, but strictly per user: other users' files and files
     * shared with this user are never matched.
     *
     * @param string[] $hashes lowercase hex SHA-1
     * @return array<string, list<array{fileId:int, path:string, size:int, mtime:int}>>
     */
    public function findForUser(string $userId, array $hashes): array {
        $hashes = array_values(array_unique(array_filter(
            array_map(static fn ($h) => strtolower(trim((string)$h)), $hashes),
            static fn ($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1,
        )));
        if ($hashes === [] || $userId === '') {
            return [];
        }
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $found = [];
        foreach (array_chunk($hashes, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'sha1')->from(self::TABLE)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->in('sha1', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $node = $userFolder->getFirstNodeById((int)$row['fileid']);
                if (!($node instanceof File)) {
                    continue;
                }
                $found[$row['sha1']][] = [
                    'fileId' => (int)$node->getId(),
                    'path' => ltrim((string)$userFolder->getRelativePath($node->getPath()), '/'),
                    'size' => (int)$node->getSize(),
                    'mtime' => (int)$node->getMTime(),
                ];
            }
            $result->closeCursor();
        }
        return $found;
    }
}
