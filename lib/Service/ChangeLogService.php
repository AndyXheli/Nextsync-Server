<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * The media feed's change log. Every add/change/move/delete of a photo or video is written
 * here for the user who owns the file; the feed replays it from a client's cursor.
 *
 * Only the fact "file X changed" is stored for adds/changes/moves: the feed reads the file's
 * current state when it answers, so replaying a change twice is harmless. Deletes are kept
 * as tombstones with the last known path.
 */
class ChangeLogService {
    public const TABLE = 'nextsync_changes';
    public const UPSERT = 1;
    public const DELETE = 2;
    public const RETENTION_DAYS = 30;
    private const FOLDER_MIME = 'httpd/unix-directory';

    public function __construct(
        private IDBConnection $db,
        private ITimeFactory $time,
        private IAppConfig $config,
        private LivePhotoService $livePhotos,
    ) {
    }

    // ---------------------------------------------------------------- reading file state

    /**
     * Owner, path and type of files straight from the file cache.
     * @param int[] $fileIds
     * @return array<int, array{owner:string, path:?string, internal:string, mime:string, isMedia:bool, isFolder:bool}>
     *         path is relative to the owner's files root, or null when outside it (trash, versions...)
     */
    public function describe(array $fileIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $fileIds))), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.fileid', 'f.path', 's.id', 'm.mimetype')
                ->from('filecache', 'f')
                ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
                ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                ->where($qb->expr()->in('f.fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $internal = (string)$row['path'];
                $mime = (string)$row['mimetype'];
                $out[(int)$row['fileid']] = [
                    'owner' => HashService::ownerFromStorageId((string)$row['id']),
                    'path' => self::relativePath($internal),
                    'internal' => $internal,
                    'mime' => $mime,
                    'isMedia' => HashService::isMedia($mime),
                    'isFolder' => $mime === self::FOLDER_MIME,
                ];
            }
            $result->closeCursor();
        }
        return $out;
    }

    /** "files/Photos/a.jpg" -> "Photos/a.jpg"; anything outside files/ -> null. */
    public static function relativePath(string $internal): ?string {
        return str_starts_with($internal, 'files/') ? substr($internal, 6) : null;
    }

    /**
     * Photos/videos at this file id: itself if it's one, every one below it if it's a folder.
     * Walks the file cache by parent id, so it works the same on every database.
     * @return array<int, array{owner:string, path:?string}>
     */
    public function mediaAt(int $fileId): array {
        $self = $this->describe([$fileId])[$fileId] ?? null;
        if ($self === null) {
            return [];
        }
        if (!$self['isFolder']) {
            return $self['isMedia'] ? [$fileId => ['owner' => $self['owner'], 'path' => $self['path']]] : [];
        }
        $found = [];
        $folders = [$fileId];
        while ($folders !== []) {
            $next = [];
            foreach (array_chunk($folders, 1000) as $chunk) {
                $qb = $this->db->getQueryBuilder();
                $qb->select('f.fileid', 'f.path', 's.id', 'm.mimetype')
                    ->from('filecache', 'f')
                    ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
                    ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                    ->where($qb->expr()->in('f.parent', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
                $result = $qb->executeQuery();
                while (($row = $result->fetch()) !== false) {
                    $mime = (string)$row['mimetype'];
                    if ($mime === self::FOLDER_MIME) {
                        $next[] = (int)$row['fileid'];
                    } elseif (HashService::isMedia($mime)) {
                        $found[(int)$row['fileid']] = [
                            'owner' => HashService::ownerFromStorageId((string)$row['id']),
                            'path' => self::relativePath((string)$row['path']),
                        ];
                    }
                }
                $result->closeCursor();
            }
            $folders = $next;
        }
        return $found;
    }

    // ---------------------------------------------------------------- writing

    /**
     * Log "added or changed" for these files as they are now (owner + current path).
     * Files outside an owner's files/ folder, non-media and files without an owner are skipped.
     * @param int[] $fileIds
     */
    public function logCurrent(array $fileIds, array $oldPaths = [], bool $withPartners = true): void {
        if ($withPartners && $fileIds !== []) {
            // A Live Photo partner's livePhotoPeer changes along with this file.
            $fileIds = array_merge($fileIds, $this->livePhotos->partnersOf(array_map('intval', $fileIds)));
        }
        $rows = [];
        foreach ($this->describe($fileIds) as $id => $d) {
            if ($d['owner'] !== '' && $d['path'] !== null && $d['isMedia']) {
                $rows[] = [$d['owner'], $id, self::UPSERT, $d['path'], $oldPaths[$id] ?? null];
            }
        }
        $this->insert($rows);
    }

    public function logDelete(string $owner, int $fileId, ?string $path): void {
        if ($owner === '') {
            return;
        }
        $path ??= $this->lastPath($fileId);
        $this->insert([[$owner, $fileId, self::DELETE, $path, null]]);
        // Its Live Photo partner, if any, no longer has one.
        if ($path !== null) {
            $this->logCurrent($this->partnersAt($owner, $path), [], false);
        }
    }

    /** Photos/videos sharing a base name with $path in the same folder of $owner's files. */
    public function partnersAt(string $owner, string $path): array {
        $dir = dirname($path);
        $internal = $dir === '.' || $dir === '' ? 'files' : 'files/' . $dir;
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid')->from('filecache', 'f')
            ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->in('s.id', $qb->createNamedParameter(['home::' . $owner, 'object::user:' . $owner], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->eq('f.path_hash', $qb->createNamedParameter(md5($internal))));
        $parent = $qb->executeQuery()->fetchOne();
        return $parent === false ? [] : $this->livePhotos->siblingsNamed((int)$parent, basename($path));
    }

    /**
     * A move finished. $before is what mediaAt() returned for the source before the move.
     * Same owner: one "changed" entry with the old path. Different owner (moved into another
     * user's storage): a tombstone for the old owner, an add for the new one.
     * @param array<int, array{owner:string, path:?string}> $before
     */
    public function logMove(array $before, int $targetId): void {
        $now = $this->describe(array_keys($before));
        $rows = [];
        foreach ($before as $id => $old) {
            $cur = $now[$id] ?? null;
            $curOk = $cur !== null && $cur['owner'] !== '' && $cur['path'] !== null && $cur['isMedia'];
            if ($curOk && $cur['owner'] === $old['owner']) {
                $rows[] = [$cur['owner'], $id, self::UPSERT, $cur['path'], $old['path']];
                continue;
            }
            if ($old['owner'] !== '' && $old['path'] !== null) {
                $rows[] = [$old['owner'], $id, self::DELETE, $old['path'], null];
            }
            if ($curOk) {
                $rows[] = [$cur['owner'], $id, self::UPSERT, $cur['path'], null];
            }
        }
        // Moves across storages give files new ids: log whatever is at the target now.
        foreach ($this->mediaAt($targetId) as $id => $cur) {
            if (!isset($before[$id]) && $cur['owner'] !== '' && $cur['path'] !== null) {
                $rows[] = [$cur['owner'], $id, self::UPSERT, $cur['path'], null];
            }
        }
        $this->insert($rows);
        // Live Photo partners: the one left behind loses its pair, one at the new place may gain it.
        $moved = array_keys($before);
        $partners = $this->livePhotos->partnersOf($moved);
        foreach ($before as $old) {
            if ($old['owner'] !== '' && $old['path'] !== null) {
                $partners = array_merge($partners, $this->partnersAt($old['owner'], $old['path']));
            }
        }
        $this->logCurrent(array_values(array_diff(array_unique($partners), $moved)), [], false);
    }

    /** @param list<array{0:string,1:int,2:int,3:?string,4:?string}> $rows owner, fileid, type, path, old_path */
    private function insert(array $rows): void {
        if ($rows === []) {
            return;
        }
        $now = $this->time->getTime();
        $this->db->beginTransaction();
        try {
            foreach ($rows as [$owner, $fileId, $type, $path, $oldPath]) {
                $qb = $this->db->getQueryBuilder();
                $qb->insert(self::TABLE)->values([
                    'user_id' => $qb->createNamedParameter($owner),
                    'fileid' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
                    'type' => $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT),
                    'path' => $qb->createNamedParameter($path),
                    'old_path' => $qb->createNamedParameter($oldPath),
                    'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Last path we logged for a file (for tombstones of files that are already gone). */
    public function lastPath(int $fileId): ?string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('path')->from(self::TABLE)
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNotNull('path'))
            ->orderBy('id', 'DESC')
            ->setMaxResults(1);
        $p = $qb->executeQuery()->fetchOne();
        return $p === false ? null : (string)$p;
    }

    // ---------------------------------------------------------------- reading the log

    /** @return list<array{id:int, fileid:int, type:int, path:?string, old_path:?string}> */
    public function read(string $userId, int $afterId, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'fileid', 'type', 'path', 'old_path')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults($limit);
        $out = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $out[] = [
                'id' => (int)$row['id'], 'fileid' => (int)$row['fileid'], 'type' => (int)$row['type'],
                'path' => $row['path'] === null ? null : (string)$row['path'],
                'old_path' => $row['old_path'] === null ? null : (string)$row['old_path'],
            ];
        }
        $result->closeCursor();
        return $out;
    }

    /** Newest log id for one user's files (uses the (user_id, id) index). 0 if none. */
    public function maxIdFor(string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('id'))->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return (int)$qb->executeQuery()->fetchOne();
    }

    public function maxId(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('id'))->from(self::TABLE);
        return (int)$qb->executeQuery()->fetchOne();
    }

    /** @return array{entries:int, oldest:int} */
    public function stats(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->selectAlias($qb->func()->min('created_at'), 'oldest')->from(self::TABLE);
        $row = $qb->executeQuery()->fetch() ?: [];
        return ['entries' => (int)($row['n'] ?? 0), 'oldest' => (int)($row['oldest'] ?? 0)];
    }

    // ---------------------------------------------------------------- retention

    /**
     * Drop entries older than the retention period. Cursors pointing before the newest dropped
     * entry get reset:true, so remember that id.
     */
    public function prune(): int {
        $cutoff = $this->time->getTime() - self::RETENTION_DAYS * 86400;
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('id'))->from(self::TABLE)
            ->where($qb->expr()->lt('created_at', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
        $maxOld = (int)$qb->executeQuery()->fetchOne();
        if ($maxOld === 0) {
            return 0;
        }
        $del = $this->db->getQueryBuilder();
        $n = $del->delete(self::TABLE)
            ->where($del->expr()->lte('id', $del->createNamedParameter($maxOld, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($maxOld > $this->prunedUpTo()) {
            $this->config->setValueInt('nextsync', 'feed_pruned_upto', $maxOld, lazy: true);
        }
        return $n;
    }

    public function prunedUpTo(): int {
        return $this->config->getValueInt('nextsync', 'feed_pruned_upto', 0, lazy: true);
    }

    /** Identifies this change log; if it's ever lost or recreated, old cursors no longer match. */
    public function epoch(): string {
        $e = $this->config->getValueString('nextsync', 'feed_epoch', '', lazy: true);
        if ($e === '') {
            $e = bin2hex(random_bytes(6));
            $this->config->setValueString('nextsync', 'feed_epoch', $e, lazy: true);
        }
        return $e;
    }
}
