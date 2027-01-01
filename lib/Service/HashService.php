<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * SHA-1 fingerprint of every photo/video, computed once on the server and stored,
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
    /** File unchanged; only its EXIF was read (images hashed before EXIF reading existed). */
    public const EXIF = 'exif';
    /** Already hashed, but now in another user's folder: re-filed under the new owner. */
    public const MOVED = 'moved';

    /** Why a file has no hash (column fail_reason). Read errors are stored as "read: <message>". */
    public const REASON_SKIPPED = 'skipped';         // not a user's photo/video (e.g. a preview); never shown
    public const REASON_UNREACHABLE = 'unreachable'; // in the file cache, but no user can open it

    public function __construct(
        private IDBConnection $db,
        private MediaTypes $media,
        private IRootFolder $rootFolder,
        private ITimeFactory $time,
        private LoggerInterface $logger,
        private ActivityService $activity,
        private ChangeLogService $changes,
        private \OCP\IConfig $systemConfig,
        private IndexPriorityService $priority,
    ) {
    }

    private static function metaDiffers(array $a, array $b): bool {
        if (!empty($a['screenshot']) !== !empty($b['screenshot'])) {
            return true;
        }
        foreach (['lat', 'lon', 'taken', 'width', 'height'] as $k) {
            $x = $a[$k] ?? null;
            $y = $b[$k] ?? null;
            if ($x === null && $y === null) {
                continue;
            }
            if ($x === null || $y === null || abs((float)$x - (float)$y) > 1e-6) {
                return true;
            }
        }
        return false;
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
    /**
     * True for a photo/video in a user's OWN files (their home storage, under files/). External
     * storage, group folders and other shared storage are left out; a file shared with someone is
     * handled once, as its owner's file.
     */
    public static function isUserMedia(Node $node): bool {
        if (!($node instanceof File) || !self::isMedia($node->getMimetype())) {
            return false;
        }
        try {
            if (self::ownerFromStorageId((string)$node->getStorage()->getId()) === '') {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
        $internal = $node->getInternalPath();
        if (!str_starts_with($internal, 'files/')) {
            return false;
        }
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
        // Always through the owner's own folder, so the file is seen as theirs (not as a share).
        $owner = $this->ownerOfFileId($fileId);
        if ($owner === '') {
            return null;
        }
        try {
            return $this->rootFolder->getUserFolder($owner)->getFirstNodeById($fileId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * File ids of photos/videos that have no hash yet, or whose mtime/size changed since hashing.
     * @return int[]
     */
    public function pendingFileIds(int $limit, ?string $userId = null, string $mode = self::MODE_DELTA): array {
        $qb = $this->pendingQuery($mode, $userId);
        $qb->select('f.fileid')->orderBy('f.fileid', 'DESC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        $ids = [];
        while (($row = $result->fetch()) !== false) {
            $ids[] = (int)$row['fileid'];
        }
        $result->closeCursor();
        return $ids;
    }

    /**
     * Next files for the background job and "Hash now": files of users waiting on their first
     * index (a phone asked GET /api/v1/index) come first, then everyone else's.
     * @return int[]
     */
    public function nextBatch(int $limit): array {
        foreach ($this->priority->waiting() as $userId) {
            $ids = $this->pendingFileIds($limit, $userId, self::MODE_INDEX);
            if ($ids !== []) {
                return $ids;
            }
            $this->priority->done($userId);
        }
        return $this->pendingFileIds($limit);
    }

    /** How many files a run in this mode would process. */
    public function countForRun(string $mode, ?string $userId = null): int {
        $qb = $this->pendingQuery($mode, $userId);
        $qb->select($qb->func()->count('f.fileid', 'n'));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * The next files for a run, in fileid order after $afterId. Walking by id means a full run
     * visits every file once even though files stay "selected" after hashing.
     * @return int[]
     */
    public function fileIdsForRun(string $mode, ?string $userId, int $afterId, int $limit): array {
        $qb = $this->pendingQuery($mode, $userId);
        $qb->select('f.fileid')
            ->andWhere($qb->expr()->gt('f.fileid', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('f.fileid', 'ASC')
            ->setMaxResults($limit);
        $result = $qb->executeQuery();
        $ids = [];
        while (($row = $result->fetch()) !== false) {
            $ids[] = (int)$row['fileid'];
        }
        $result->closeCursor();
        return $ids;
    }

    /**
     * Moved to another user's folder with the same file id (files:transfer-ownership, or data
     * moved between users and rescanned): the row still names the old owner.
     */
    private function ownerChanged(IQueryBuilder $qb): ICompositeExpression {
        return $qb->expr()->andX(
            $qb->expr()->neq('s.id', $qb->func()->concat($qb->createNamedParameter('home::'), 'h.user_id')),
            $qb->expr()->neq('s.id', $qb->func()->concat($qb->createNamedParameter('object::user:'), 'h.user_id')),
        );
    }

    /**
     * Index progress for one user, for GET /api/v1/index. Counts the same files the hash check
     * can return (their own photos and videos).
     * @return array{total:int, hashed:int, pending:int, failed:int, complete:bool, updated:int}
     */
    public function indexProgress(string $userId): array {
        $total = $this->countForRun(self::MODE_FULL, $userId);
        $pending = $this->countForRun(self::MODE_INDEX, $userId);
        // Unreadable and unchanged since: retried only when the file changes, so it can't block.
        $qb = $this->pendingQuery(self::MODE_FULL, $userId);
        $qb->select($qb->func()->count('f.fileid', 'n'))
            ->andWhere($qb->expr()->eq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->eq('h.mtime', 'f.mtime'))
            ->andWhere($qb->expr()->eq('h.size', 'f.size'))
            ->andWhere($qb->expr()->eq('h.user_id', $qb->createNamedParameter($userId)));
        $failed = (int)$qb->executeQuery()->fetchOne();
        return [
            'total' => $total,
            'hashed' => max(0, $total - $pending - $failed),
            'pending' => $pending,
            'failed' => $failed,
            'complete' => $pending === 0,
            'updated' => time(),
        ];
    }

    /**
     * Per-user counts for the admin page: photos/videos in each user's own folders, and how many
     * of them have no usable hash yet.
     * @return array<string, array{total:int, pending:int}>
     */
    public function indexByUser(): array {
        $out = [];
        foreach (['total' => self::MODE_FULL, 'pending' => self::MODE_INDEX] as $key => $mode) {
            $qb = $this->pendingQuery($mode);
            $qb->select('s.id')->selectAlias($qb->func()->count('f.fileid'), 'n')->groupBy('s.id');
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $u = self::ownerFromStorageId((string)$row['id']);
                $out[$u] ??= ['total' => 0, 'pending' => 0];
                $out[$u][$key] += (int)$row['n'];
            }
            $result->closeCursor();
        }
        return $out;
    }

    /** Stored sha1 for a file ('' if none or unreadable). */
    public function storedSha1(int $fileId): string {
        return $this->row($fileId)['sha1'] ?? '';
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
     * @return array{hashed:int, failed:int, unverified:int, exifPending:int}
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

        // Only files that still exist (Nextcloud drops a file from its list when it finds it gone).
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('h.fileid', 'n'))->from(self::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->where($qb->expr()->eq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('h.fail_reason'),
                $qb->expr()->neq('h.fail_reason', $qb->createNamedParameter(self::REASON_SKIPPED)),
            ));
        $failed = (int)$qb->executeQuery()->fetchOne();

        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('h.fileid', 'n'))->from(self::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->eq('h.exif_state', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->media->where($qb))
            ->andWhere($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')));
        $exifPending = (int)$qb->executeQuery()->fetchOne();

        return ['hashed' => $hashed, 'failed' => $failed, 'unverified' => $unverified, 'exifPending' => $exifPending];
    }

    /** Run modes: occ nextsync:delta and occ nextsync:full. */
    public const MODE_DELTA = 'delta';
    public const MODE_FULL = 'full';
    public const MODES = [self::MODE_DELTA, self::MODE_FULL];
    /**
     * Files with no usable hash yet, so the check can't find them: never hashed, changed since,
     * or moved in from another user. Unlike delta, unconfirmed upload hashes and unread EXIF
     * don't count (the hash is there and usable). Used for GET /api/v1/index; not an occ mode.
     */
    public const MODE_INDEX = 'index';

    /**
     * Photos/videos a run should process:
     *  delta       - never hashed, changed since hashed (mtime/size), upload fingerprint not yet
     *                confirmed, or EXIF not read yet (what the background job does);
     *  full        - every photo and video.
     * Optionally only files in one user's own storage.
     */
    private function pendingQuery(string $mode = self::MODE_DELTA, ?string $userId = null): IQueryBuilder {
        $qb = $this->db->getQueryBuilder();
        $qb->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->leftJoin('f', self::TABLE, 'h', $qb->expr()->eq('h.fileid', 'f.fileid'))
            ->where($this->media->where($qb))
            ->andWhere($qb->expr()->gt('f.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        // Only users' own folders: their home storage, under files/.
        $qb->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')));
        if ($userId !== null) {
            $qb->andWhere($qb->expr()->in('s.id', $qb->createNamedParameter(
                ['home::' . $userId, 'object::user:' . $userId], IQueryBuilder::PARAM_STR_ARRAY)));
        } else {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->like('s.id', $qb->createNamedParameter('home::%')),
                $qb->expr()->like('s.id', $qb->createNamedParameter('object::user:%')),
            ));
        }
        if ($mode === self::MODE_INDEX) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('h.fileid'),
                $qb->expr()->neq('h.mtime', 'f.mtime'),
                $qb->expr()->neq('h.size', 'f.size'),
                $this->ownerChanged($qb),
            ));
        }
        if ($mode === self::MODE_DELTA) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('h.fileid'),
                $qb->expr()->eq('h.verified', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
                $qb->expr()->eq('h.exif_state', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
                $qb->expr()->neq('h.mtime', 'f.mtime'),
                $qb->expr()->neq('h.size', 'f.size'),
                $this->ownerChanged($qb),
            ));
        }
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
        if ($this->ownerOfFileId($fileId) === '') {
            // Not in a user's own folder (external storage, group folder...): ignored entirely.
            $this->delete($fileId);
            return self::SKIPPED;
        }
        $node = $this->resolve($fileId);
        if ($node === null) {
            $this->storeCacheMeta($fileId, '', self::REASON_UNREACHABLE);
            return self::MISSING;
        }
        $result = $this->hashNode($node, $force);
        if ($result === self::SKIPPED) {
            // Not user media (e.g. a preview): park it so the backfill doesn't pick it up again.
            $this->storeCacheMeta($fileId, '', self::REASON_SKIPPED);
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
                $moved = $row['user_id'] !== $owner;
                if ($moved) {
                    $this->store($fileId, $row['sha1'], $mtime, $size, $owner);
                }
                if ($row['sha1'] !== '') {
                    $this->writeChecksum($node, $row['sha1']);
                }
                if ($row['exif_state'] === 0 && $row['sha1'] !== '') {
                    // Hashed before location/date reading existed: read only what's needed
                    // (the start of an image, the metadata box of a video), not the whole file.
                    $exif = $this->readLocation($node);
                    $this->store($fileId, $row['sha1'], $mtime, $size, $owner, true, $exif ?? ['lat' => null, 'lon' => null, 'taken' => null, 'width' => null, 'height' => null]);
                    $this->activity->tick($node->getPath(), 0, true);
                    return self::EXIF;
                }
                return $moved ? self::MOVED : self::UNCHANGED;
            }
        }

        try {
            $stream = $node->fopen('r');
            if ($stream === false) {
                throw new \RuntimeException('could not open file');
            }
            $ctx = hash_init('sha1');
            $head = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false) {
                    throw new \RuntimeException('read failed');
                }
                hash_update($ctx, $chunk);
                if (strlen($head) < ExifReader::HEAD_BYTES) {
                    $head .= substr($chunk, 0, ExifReader::HEAD_BYTES - strlen($head));
                }
            }
            fclose($stream);
            $sha1 = hash_final($ctx);
            // GPS and date taken: images from EXIF (already in $head), videos from their metadata box.
            $exif = str_starts_with($node->getMimetype(), 'image/')
                ? ExifReader::fromHead($head)
                : ($this->readLocation($node) ?? ['lat' => null, 'lon' => null, 'taken' => null, 'width' => null, 'height' => null]);
        } catch (\Throwable $e) {
            $this->logger->info('NextSync: could not hash file ' . $fileId . ': ' . $e->getMessage(), ['app' => 'nextsync']);
            $this->store($fileId, '', $mtime, $size, $owner, true, null, 'read: ' . mb_substr($e->getMessage() ?: get_class($e), 0, 240));
            $this->activity->tick($node->getPath(), 0, false);
            return self::FAILED;
        }

        $claimed = $row ?? $this->row($fileId);
        if ($claimed !== null && !$claimed['verified'] && $claimed['sha1'] !== '' && $claimed['sha1'] !== $sha1) {
            $this->logger->warning('NextSync: upload checksum for file ' . $fileId . ' did not match its content; corrected', ['app' => 'nextsync']);
        }
        $this->store($fileId, $sha1, $mtime, $size, $owner, true, $exif);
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
        if (!($node instanceof File) || !self::isMedia($node->getMimetype()) || preg_match('/^[0-9a-f]{40}$/', $sha1) !== 1) {
            return;
        }
        // Only files in a user's own folder (also when uploaded into it through a share).
        $where = $this->changes->describe([(int)$node->getId()])[(int)$node->getId()] ?? null;
        if ($where === null || $where['owner'] === '' || $where['path'] === null) {
            return;
        }
        $row = $this->row((int)$node->getId());
        if ($row !== null && $row['verified'] && $row['sha1'] === $sha1
            && (int)$row['mtime'] === (int)$node->getMTime() && (int)$row['size'] === (int)$node->getSize()) {
            return; // already verified with this exact content
        }
        $this->store((int)$node->getId(), $sha1, (int)$node->getMTime(), (int)$node->getSize(), $where['owner'], false);
    }

    /** GPS and date taken: images from EXIF, videos (MP4/QuickTime) from their metadata box. */
    private function readLocation(File $node): ?array {
        if (str_starts_with($node->getMimetype(), 'video/')) {
            try {
                $stream = $node->fopen('r');
                if ($stream === false) {
                    return null;
                }
                $r = VideoMetaReader::fromStream($stream);
                fclose($stream);
                return $r;
            } catch (\Throwable $e) {
                $this->logger->warning('NextSync: could not read the date/location of video ' . $node->getId() . ' (' . $node->getName() . '): ' . $e->getMessage(), ['exception' => $e]);
                return null;
            }
        }
        return $this->readExif($node);
    }

    /** EXIF from the first bytes of the file only (no full read). */
    private function readExif(File $node): ?array {
        try {
            $stream = $node->fopen('r');
            if ($stream === false) {
                return null;
            }
            // Most photos keep EXIF and size in the first 256 KB; read further only if needed.
            $head = '';
            $result = null;
            foreach ([256 * 1024, ExifReader::HEAD_BYTES] as $limit) {
                while (!feof($stream) && strlen($head) < $limit) {
                    $chunk = fread($stream, min(1024 * 1024, $limit - strlen($head)));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $head .= $chunk;
                }
                $result = ExifReader::fromHead($head);
                $found = $result['lat'] !== null || $result['taken'] !== null;
                // JPEG and PNG keep EXIF before the picture data: once the size is known, there's no more to find.
                $exifFirst = str_starts_with($head, "\xFF\xD8") || str_starts_with($head, "\x89PNG");
                if (feof($stream) || ($result['width'] !== null && ($found || $exifFirst))) {
                    break;
                }
            }
            fclose($stream);
            return $result;
        } catch (\Throwable $e) {
            $this->logger->warning('NextSync: could not read the date/location of photo ' . $node->getId() . ' (' . $node->getName() . '): ' . $e->getMessage(), ['exception' => $e]);
            return null;
        }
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
    private function storeCacheMeta(int $fileId, string $sha1, ?string $reason = null): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('mtime', 'size')->from('filecache')
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        $row = $qb->executeQuery()->fetch();
        if ($row === false) {
            $this->delete($fileId);
            return;
        }
        $this->store($fileId, $sha1, (int)$row['mtime'], (int)$row['size'], $this->ownerOfFileId($fileId), true, null, $reason);
    }

    private function row(int $fileId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('sha1', 'mtime', 'size', 'user_id', 'verified', 'exif_lat', 'exif_lon', 'exif_taken', 'exif_state', 'width', 'height', 'exif_screenshot')->from(self::TABLE)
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
        $row['exif'] = [
            'lat' => $row['exif_lat'] === null ? null : (float)$row['exif_lat'],
            'lon' => $row['exif_lon'] === null ? null : (float)$row['exif_lon'],
            'taken' => $row['exif_taken'] === null ? null : (int)$row['exif_taken'],
            'width' => $row['width'] === null ? null : (int)$row['width'],
            'height' => $row['height'] === null ? null : (int)$row['height'],
            'screenshot' => (int)($row['exif_screenshot'] ?? 0) === 1,
        ];
        $row['exif_state'] = (int)($row['exif_state'] ?? 0);
        return $row;
    }

    /**
     * @param array{lat:?float, lon:?float, taken:?int}|null $exif newly read EXIF; null keeps what the row had
     */
    private function store(int $fileId, string $sha1, int $mtime, int $size, string $userId, bool $verified = true, ?array $exif = null, ?string $failReason = null): void {
        $previous = $this->row($fileId);
        $none = ['lat' => null, 'lon' => null, 'taken' => null, 'width' => null, 'height' => null, 'screenshot' => false];
        if ($exif !== null) {
            $exif += $none;
            $exifState = 1;
        } elseif ($previous !== null) {
            $exif = $previous['exif'];
            $exifState = $previous['exif_state'];
        } else {
            $exif = $none;
            $exifState = 0;
        }
        if ($sha1 === '') {
            $exifState = 1; // unreadable/parked: don't come back for EXIF until the file changes
        }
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
                'exif_lat' => $qb->createNamedParameter($exif['lat']),
                'exif_lon' => $qb->createNamedParameter($exif['lon']),
                'exif_taken' => $qb->createNamedParameter($exif['taken'], $exif['taken'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
                'exif_state' => $qb->createNamedParameter($exifState, IQueryBuilder::PARAM_INT),
                'width' => $qb->createNamedParameter($exif['width'], $exif['width'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
                'height' => $qb->createNamedParameter($exif['height'], $exif['height'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
                'exif_screenshot' => $qb->createNamedParameter(empty($exif['screenshot']) ? 0 : 1, IQueryBuilder::PARAM_INT),
                'fail_reason' => $qb->createNamedParameter($sha1 === '' ? $failReason : null),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        // The media feed sends a change when sha1 arrives or is corrected, and when location,
        // date or size are found or change.
        $moved = $previous !== null && $previous['user_id'] !== '' && $previous['user_id'] !== $userId;
        if ($moved) {
            // Now belongs to someone else: the old owner's phones drop it, the new owner's get it.
            try {
                $this->changes->logDelete($previous['user_id'], $fileId, null);
            } catch (\Throwable $e) {
                $this->logger->warning('NextSync: could not tell ' . $previous['user_id'] . '\'s phones that file ' . $fileId . ' moved away: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
        $newSha1 = $sha1 !== '' && ($moved || $previous === null || $previous['sha1'] !== $sha1);
        $metaChanged = $previous !== null && $sha1 !== '' && self::metaDiffers($previous['exif'], $exif);
        if ($newSha1 || $metaChanged) {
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
            $ids = $this->nextBatch($batch);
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
     * Files that could not be hashed, with where they are and why.
     * @return list<array{fileId:int, user:string, path:string, disk:?string, size:int, reason:string, at:int}>
     */
    public function failedFiles(int $limit = 50): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'h.fail_reason', 'h.hashed_at', 'f.path', 'f.size', 's.id')->from(self::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->leftJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->eq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('h.fail_reason'),
                $qb->expr()->neq('h.fail_reason', $qb->createNamedParameter(self::REASON_SKIPPED)),
            ))
            ->orderBy('h.hashed_at', 'DESC')
            ->setMaxResults($limit);
        $result = $qb->executeQuery();
        $out = [];
        while (($row = $result->fetch()) !== false) {
            $storage = (string)($row['id'] ?? '');
            $internal = (string)$row['path'];
            $owner = self::ownerFromStorageId($storage);
            $out[] = [
                'fileId' => (int)$row['fileid'],
                'user' => $owner,
                // Path the user sees in Files, or the storage and its internal path if it has no owner.
                'path' => $owner !== '' && str_starts_with($internal, 'files/') ? substr($internal, 6) : ($storage . ' ' . $internal),
                'disk' => $this->diskPath($storage, $internal),
                'size' => (int)$row['size'],
                'reason' => self::describeReason($row['fail_reason'] === null ? null : (string)$row['fail_reason']),
                'at' => (int)$row['hashed_at'],
            ];
        }
        $result->closeCursor();
        return $out;
    }

    /** Where the file is on the server's disk, when it's on local storage. */
    public function diskPath(string $storageId, string $internal): ?string {
        if (str_starts_with($storageId, 'home::')) {
            $data = rtrim($this->systemConfig->getSystemValueString('datadirectory', ''), '/');
            return $data === '' ? null : $data . '/' . substr($storageId, 6) . '/' . $internal;
        }
        if (str_starts_with($storageId, 'local::')) {
            return rtrim(substr($storageId, 7), '/') . '/' . $internal;
        }
        return null; // object storage, SMB, etc.: no local file
    }

    public static function describeReason(?string $reason): string {
        if ($reason === self::REASON_UNREACHABLE) {
            return 'Not reachable: the file is in its owner\'s folder in Nextcloud\'s file list, but the owner\'s '
                . 'account can\'t open it (account removed or a stale entry; occ files:scan --all clears stale entries)';
        }
        if ($reason !== null && str_starts_with($reason, 'read: ')) {
            return 'Could not read the file: ' . substr($reason, 6);
        }
        return 'Unknown (recorded before reasons were kept)';
    }

    /** Forget failed rows so they're tried again. Returns how many. */
    public function retryFailed(): int {
        $qb = $this->db->getQueryBuilder();
        return $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('fail_reason'),
                $qb->expr()->neq('fail_reason', $qb->createNamedParameter(self::REASON_SKIPPED)),
            ))
            ->executeStatement();
    }

    public function delete(int $fileId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }


    public const TRASH_TABLE = 'nextsync_hash_trash';

    /**
     * A file went to the trash: keep its fingerprint aside (not in the hash table, so it doesn't
     * count anywhere) so it can come back as it was if the file is restored.
     * @param int[] $fileIds
     */
    public function park(array $fileIds): void {
        $now = time();
        foreach (array_chunk(array_values(array_unique($fileIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from(self::TABLE)
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();
            foreach ($rows as $row) {
                if ((string)($row['sha1'] ?? '') === '') {
                    continue; // nothing worth keeping
                }
                $id = (int)$row['fileid'];
                $del = $this->db->getQueryBuilder();
                $del->delete(self::TRASH_TABLE)
                    ->where($del->expr()->eq('fileid', $del->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
                $ins = $this->db->getQueryBuilder();
                $ins->insert(self::TRASH_TABLE)->values([
                    'fileid' => $ins->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                    'data' => $ins->createNamedParameter(json_encode($row)),
                    'trashed_at' => $ins->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            }
            $this->deleteRows($chunk);
        }
    }

    /**
     * Files came back from the trash with their old ids: put their fingerprints back when the file
     * is unchanged (same size and date). Returns the ids that still need fingerprinting.
     * @param int[] $fileIds
     * @return int[]
     */
    public function unpark(array $fileIds): array {
        $left = array_fill_keys(array_map('intval', $fileIds), true);
        foreach (array_chunk(array_keys($left), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('t.fileid', 't.data', 'f.mtime', 'f.size')->from(self::TRASH_TABLE, 't')
                ->innerJoin('t', 'filecache', 'f', $qb->expr()->eq('f.fileid', 't.fileid'))
                ->where($qb->expr()->in('t.fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();
            foreach ($rows as $r) {
                $id = (int)$r['fileid'];
                $data = json_decode((string)$r['data'], true);
                if (is_array($data) && (int)($data['size'] ?? -1) === (int)$r['size'] && (int)($data['mtime'] ?? -1) === (int)$r['mtime']) {
                    $this->deleteRows([$id]);
                    $ins = $this->db->getQueryBuilder();
                    $values = [];
                    foreach ($data as $col => $v) {
                        $values[$col] = $v === null
                            ? $ins->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                            : $ins->createNamedParameter((string)$v);
                    }
                    $ins->insert(self::TABLE)->values($values)->executeStatement();
                    unset($left[$id]);
                }
            }
            $del = $this->db->getQueryBuilder();
            $del->delete(self::TRASH_TABLE)
                ->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        return array_keys($left);
    }

    /** @param int[] $fileIds */
    private function deleteRows(array $fileIds): void {
        $del = $this->db->getQueryBuilder();
        $del->delete(self::TABLE)
            ->where($del->expr()->in('fileid', $del->createNamedParameter($fileIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->executeStatement();
    }

    /** Forget kept fingerprints of files that are gone for good (trash emptied or expired). */
    public function cleanupTrash(int $limit = 1000): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('t.fileid')->from(self::TRASH_TABLE, 't')
            ->leftJoin('t', 'filecache', 'f', $qb->expr()->eq('f.fileid', 't.fileid'))
            ->where($qb->expr()->isNull('f.fileid'))
            ->setMaxResults($limit);
        $ids = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
        foreach (array_chunk($ids, 500) as $chunk) {
            $del = $this->db->getQueryBuilder();
            $del->delete(self::TRASH_TABLE)
                ->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        return count($ids);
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
                $this->logger->warning('NextSync: could not record removed file ' . $id . ' for ' . $owner . ': ' . $e->getMessage(), ['exception' => $e]);
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $del = $this->db->getQueryBuilder();
            $del->delete(self::TABLE)
                ->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        try {
            $this->cleanupTrash($limit);
        } catch (\Throwable $e) {
            // table missing until the upgrade has run
        }
        return count($ids);
    }

    /**
     * The user's own files with identical content (same SHA-1), grouped: [[fileId, ...], ...].
     * Only groups of two or more; files of other users never count.
     */
    public function duplicateGroups(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('sha1')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->neq('sha1', $qb->createNamedParameter('')))
            ->groupBy('sha1')
            ->having($qb->expr()->gt($qb->func()->count('fileid'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        $sums = [];
        $result = $qb->executeQuery();
        while (($h = $result->fetchOne()) !== false) {
            $sums[] = (string)$h;
        }
        $result->closeCursor();
        $groups = [];
        foreach (array_chunk($sums, 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'sha1')->from(self::TABLE)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->in('sha1', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            $result = $qb->executeQuery();
            while (($r = $result->fetch()) !== false) {
                $groups[(string)$r['sha1']][] = (int)$r['fileid'];
            }
            $result->closeCursor();
        }
        return array_values(array_filter($groups, static fn ($g) => count($g) > 1));
    }

    /**
     * Which of these hashes does THIS user already have in their own files?
     * Strictly per user: other users' files and files shared with this user are never matched.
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
