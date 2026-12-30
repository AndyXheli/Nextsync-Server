<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The library table (nextsync_media): one row per photo/video in a user's own folder, with its
 * date taken, folder, flags, location and place. Kept up to date from the change log (uploads,
 * moves, deletes, edits, fingerprinting), so reading a user's library is one indexed query
 * instead of rebuilding it from all their files.
 *
 * When a user's rows need building (first time, older format, change log pruned past them, too
 * many changes at once), sync() builds them there and then, once: about 4 seconds for 20,000
 * photos. Only one request builds; others wait for it.
 */
class MediaIndexService {
    public const TABLE = 'nextsync_media';
    /** Worked-out memories (MemoriesService); built from this table, so forgotten with it. */
    public const MEMORIES = 'nextsync_memories';
    public const STATE = 'nextsync_media_state';
    /** Bump when what a row holds changes: every user's rows are rebuilt. */
    /** Raise when how rows are worked out changes: every user's index is rebuilt once. 2: screenshots. */
    public const FORMAT = 2;
    /** More changes than this since the last sync: rebuild in the background instead. */
    private const MAX_CHANGES = 20000;
    /** How often to look for files that arrived without a change (files:scan), in seconds. */
    private const CHECK_EVERY = 3600;

    /**
     * user => [when, version]: synced at most once a second (a request asks several times; cron
     * runs many jobs in one process, so it isn't kept longer).
     * @var array<string, array{0: float, 1: string}>
     */
    private array $memo = [];

    public function __construct(
        private IDBConnection $db,
        private MediaTypes $media,
        private ChangeLogService $changes,
        private PlaceFinder $places,
        private PlaceListService $placeList,
        private ILockingProvider $locking,
        private LoggerInterface $logger,
    ) {
    }

    /** Bring the user's rows up to date. Returns a version string that changes whenever the rows do. */
    public function sync(string $userId, int $storage): string {
        $now = microtime(true);
        if (isset($this->memo[$userId]) && $now - $this->memo[$userId][0] < 1.0) {
            return $this->memo[$userId][1];
        }
        $v = $this->doSync($userId, $storage);
        if ($v === null) {
            $this->rebuildOnce($userId, $storage);
            $v = $this->doSync($userId, $storage) ?? 'unready';
        }
        $this->memo[$userId] = [$now, $v];
        return $v;
    }

    /** Forget what this request knows (after a change made in this request). */
    public function forget(?string $userId = null): void {
        if ($userId === null) {
            $this->memo = [];
        } else {
            unset($this->memo[$userId]);
        }
    }

    /** null: the rows need building first. */
    private function doSync(string $userId, int $storage): ?string {
        $state = $this->state($userId);
        if ($state === null || $state['format'] !== self::FORMAT || $state['storage'] !== $storage
            || $state['change_id'] < $this->changes->prunedUpTo()) {
            return null;
        }
        $now = time();
        $latest = $this->changes->maxIdFor($userId);
        try {
            if ($latest > $state['change_id']) {
                if (!$this->applyChanges($userId, $storage, $state['change_id'], $latest)) {
                    return null;
                }
                $state['change_id'] = $latest;
                $this->saveState($userId, ['change_id' => $latest]);
            }
            if ($now - $state['checked_at'] >= self::CHECK_EVERY) {
                $state['max_fileid'] = $this->catchUpNewFiles($userId, $storage, $state['max_fileid']);
                $this->dropMissing($userId, $storage);
                $state['checked_at'] = $now;
                $this->saveState($userId, ['checked_at' => $now, 'max_fileid' => $state['max_fileid']]);
            }
            $built = (int)($this->placeList->info()['built'] ?? 0);
            if ($built !== $state['places_built']) {
                $this->refreshPlaces($userId);
                $state['places_built'] = $built;
                $this->saveState($userId, ['places_built' => $built]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('NextSync: library table update failed for ' . $userId . ', building it again: ' . $e->getMessage(), ['exception' => $e]);
            return null;
        }
        return self::FORMAT . ':' . $state['change_id'] . ':' . $state['max_fileid'] . ':' . $state['places_built'] . ':' . $state['built_at'] . ':' . $state['checked_at'];
    }

    /** [fileId, taken, parent, flags] newest first: the shape LibraryService::index() returns. */
    public function entries(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid', 'taken', 'parent', 'flags')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('taken', 'DESC')->addOrderBy('fileid', 'DESC');
        $out = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch(\PDO::FETCH_NUM)) !== false) {
            $out[] = [(int)$r[0], (int)$r[1], (int)$r[2], (int)$r[3]];
        }
        $result->closeCursor();
        return $out;
    }

    /** [[fileId, lat, lon], ...] of the user's located, not archived photos. */
    public function points(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid', 'lat', 'lon', 'flags')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNotNull('lat'));
        $out = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            if (((int)$r['flags'] & LibraryService::F_ARCHIVED) === 0 && $r['lon'] !== null) {
                $out[] = [(int)$r['fileid'], round((float)$r['lat'], 5), round((float)$r['lon'], 5)];
            }
        }
        $result->closeCursor();
        return $out;
    }

    /** [fileId => [place, country]] of the user's not archived photos with a known place. */
    public function placeMap(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid', 'place', 'country', 'flags')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNotNull('place'));
        $out = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            if (((int)$r['flags'] & LibraryService::F_ARCHIVED) === 0 && (string)$r['place'] !== '') {
                $out[(int)$r['fileid']] = [(string)$r['place'], (string)($r['country'] ?? '')];
            }
        }
        $result->closeCursor();
        return $out;
    }

    // ------------------------------------------------------------------- building

    /**
     * Build the user's rows unless another request is already doing it (then wait for that one,
     * up to a minute).
     */
    private function rebuildOnce(string $userId, int $storage): void {
        $lock = 'nextsync/library/' . $userId;
        try {
            $this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        } catch (LockedException $e) {
            for ($i = 0; $i < 60; $i++) {
                sleep(1);
                if ($this->doSync($userId, $storage) !== null) {
                    return;
                }
            }
            return;
        }
        try {
            // It may have been built while we waited for the lock.
            if ($this->doSync($userId, $storage) === null) {
                $this->rebuild($userId, $storage);
            }
        } finally {
            $this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    /** Build all of a user's rows from their files. @return int rows */
    public function rebuild(string $userId, int $storage): int {
        // Changes after this point are applied by the next sync.
        $changeId = $this->changes->maxIdFor($userId);
        $built = (int)($this->placeList->info()['built'] ?? 0);
        [$rows, $maxFileId] = $this->buildRows($storage, null);
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->delete(self::TABLE)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
            $this->insertRows($userId, $rows);
            $del = $this->db->getQueryBuilder();
            $del->delete(self::STATE)->where($del->expr()->eq('user_id', $del->createNamedParameter($userId)))->executeStatement();
            $ins = $this->db->getQueryBuilder();
            $ins->insert(self::STATE)->values([
                'user_id' => $ins->createNamedParameter($userId),
                'storage' => $ins->createNamedParameter($storage, IQueryBuilder::PARAM_INT),
                'format' => $ins->createNamedParameter(self::FORMAT, IQueryBuilder::PARAM_INT),
                'change_id' => $ins->createNamedParameter($changeId, IQueryBuilder::PARAM_INT),
                'max_fileid' => $ins->createNamedParameter($maxFileId, IQueryBuilder::PARAM_INT),
                'places_built' => $ins->createNamedParameter($built, IQueryBuilder::PARAM_INT),
                'checked_at' => $ins->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
                'built_at' => $ins->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        unset($this->memo[$userId]);
        return count($rows);
    }

    /** A user's rows and state (user deleted, or to force a rebuild). */
    /**
     * A short fingerprint of the user's photos: changes when a photo is added, removed, archived,
     * re-dated or gets another place or position, and not otherwise. One indexed query.
     */
    public function fingerprint(string $userId): string {
        $qb = $this->db->getQueryBuilder();
        $f = $qb->func();
        $qb->selectAlias($f->count('fileid'), 'n')->selectAlias($f->max('fileid'), 'maxid')
            ->selectAlias($f->sum('fileid'), 'ids')->selectAlias($f->sum('taken'), 'taken')
            ->selectAlias($f->sum('flags'), 'flags')->selectAlias($f->count('place'), 'placed')
            ->selectAlias($f->count('lat'), 'located')->selectAlias($f->sum('lat'), 'lat')->selectAlias($f->sum('lon'), 'lon')
            ->from(self::TABLE)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $row = $result->fetch(\PDO::FETCH_NUM) ?: [];
        $result->closeCursor();
        $row[] = (int)($this->placeList->info()['built'] ?? 0);
        return md5(implode('|', array_map(static fn ($v) => (string)$v, $row)));
    }

    public function forgetUser(string $userId): void {
        foreach ([self::TABLE, self::STATE, self::MEMORIES] as $t) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($t)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
        }
        unset($this->memo[$userId]);
    }

    /** Users whose rows are ready, and how many rows. */
    public function stats(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*'))->from(self::STATE)
            ->where($qb->expr()->eq('format', $qb->createNamedParameter(self::FORMAT, IQueryBuilder::PARAM_INT)));
        $users = (int)$qb->executeQuery()->fetchOne();
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*'))->from(self::TABLE);
        return ['users' => $users, 'rows' => (int)$qb->executeQuery()->fetchOne()];
    }

    /**
     * Apply the user's change log entries (from, to]: rebuild the rows of every folder a changed
     * file is in now or was in before (a Live Photo's two halves are matched within a folder).
     * @return bool false when there are too many to do here
     */
    private function applyChanges(string $userId, int $storage, int $from, int $to): bool {
        $ids = [];
        $after = $from;
        while ($after < $to) {
            $batch = $this->changes->read($userId, $after, 5000);
            if ($batch === []) {
                break;
            }
            foreach ($batch as $c) {
                if ($c['id'] > $to) {
                    break 2;
                }
                $ids[$c['fileid']] = true;
                $after = $c['id'];
            }
            if (count($ids) > self::MAX_CHANGES) {
                return false;
            }
        }
        $ids = array_keys($ids);
        if ($ids === []) {
            return true;
        }
        // Folders the files are in now (in this user's storage) and were in before (our rows).
        $parents = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('parent')->from('filecache')
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)));
            foreach ($qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) as $p) {
                $parents[(int)$p] = true;
            }
            $qb = $this->db->getQueryBuilder();
            $qb->select('parent')->from(self::TABLE)
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
            foreach ($qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) as $p) {
                $parents[(int)$p] = true;
            }
        }
        $this->refreshFolders($userId, $storage, array_keys($parents), $ids);
        return true;
    }

    /** Files added without a change (files:scan): newer file ids than any seen. @return int new max file id */
    private function catchUpNewFiles(string $userId, int $storage, int $maxFileId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.parent')->from('filecache', 'f')
            ->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->media->where($qb))
            ->andWhere($qb->expr()->gt('f.fileid', $qb->createNamedParameter($maxFileId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')));
        $parents = [];
        $ids = [];
        $max = $maxFileId;
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $ids[] = (int)$r['fileid'];
            $parents[(int)$r['parent']] = true;
            $max = max($max, (int)$r['fileid']);
        }
        $result->closeCursor();
        if ($parents !== []) {
            $this->refreshFolders($userId, $storage, array_keys($parents), $ids);
        }
        return $max;
    }

    /** Rows of files that are gone without a change (removed outside Nextcloud, then files:scan). */
    private function dropMissing(string $userId, int $storage): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('m.fileid')->from(self::TABLE, 'm')
            ->leftJoin('m', 'filecache', 'f', $qb->expr()->andX(
                $qb->expr()->eq('f.fileid', 'm.fileid'),
                $qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)),
            ))
            ->where($qb->expr()->eq('m.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNull('f.fileid'));
        $gone = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
        foreach (array_chunk($gone, 500) as $chunk) {
            $del = $this->db->getQueryBuilder();
            $del->delete(self::TABLE)->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
        }
    }

    /** Rebuild the rows of these folders (and drop rows of these files wherever they were). */
    private function refreshFolders(string $userId, int $storage, array $parents, array $fileIds): void {
        $rows = [];
        foreach (array_chunk($parents, 500) as $chunk) {
            [$part] = $this->buildRows($storage, $chunk);
            $rows += $part;
        }
        $this->db->beginTransaction();
        try {
            foreach (array_chunk($parents, 500) as $chunk) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete(self::TABLE)
                    ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                    ->andWhere($qb->expr()->in('parent', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->executeStatement();
            }
            foreach (array_chunk(array_values(array_unique(array_merge($fileIds, array_keys($rows)))), 500) as $chunk) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete(self::TABLE)
                    ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->executeStatement();
            }
            $this->insertRows($userId, $rows);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Place names again for every located row (the town list was updated). */
    private function refreshPlaces(string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid', 'lat', 'lon', 'place', 'country')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNotNull('lat'));
        $rows = $qb->executeQuery()->fetchAll();
        $this->db->beginTransaction();
        try {
            foreach ($rows as $r) {
                [$place, $country] = $this->placeOf((float)$r['lat'], (float)$r['lon']);
                if ($place === $r['place'] && $country === $r['country']) {
                    continue;
                }
                $u = $this->db->getQueryBuilder();
                $u->update(self::TABLE)
                    ->set('place', $u->createNamedParameter($place, $place === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
                    ->set('country', $u->createNamedParameter($country, $country === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
                    ->where($u->expr()->eq('fileid', $u->createNamedParameter((int)$r['fileid'], IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @var array<string, array{0:?string,1:?string}> */
    private array $placeMemo = [];

    /** [place, country] for a location (null, null when no town is near). */
    private function placeOf(float $lat, float $lon): array {
        // Neighbouring photos share a lookup (about 1 km cells).
        $key = round($lat, 2) . ',' . round($lon, 2);
        if (!isset($this->placeMemo[$key])) {
            $p = $this->places->findPlace(round($lat, 2), round($lon, 2));
            $this->placeMemo[$key] = $p !== null && $p[0] !== ''
                ? [mb_substr((string)$p[0], 0, 200), $p[1] !== '' ? strtoupper(substr((string)$p[1], 0, 2)) : null]
                : [null, null];
        }
        return $this->placeMemo[$key];
    }

    /**
     * Rows for a storage's photos and videos (only in these folders, if given), worked out the
     * same way the library always was: date taken edited > file > modified, flags, location,
     * and the video half of a Live Photo left out (its photo gets the Live flag).
     * @return array{0: array<int, array>, 1: int} [fileId => row], highest file id seen
     */
    private function buildRows(int $storage, ?array $parents): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.parent', 'f.name', 'f.path', 'f.mtime', 'm.mimetype', 'h.exif_taken', 'h.exif_lat', 'h.exif_lon', 'h.exif_screenshot', 'e.taken', 'e.archived', 'e.lat', 'e.lon', 'e.no_location')
            ->selectAlias('e.fileid', 'e_fileid')
            ->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->leftJoin('f', HashService::TABLE, 'h', $qb->expr()->eq('h.fileid', 'f.fileid'))
            ->leftJoin('f', LibraryService::EDITS, 'e', $qb->expr()->eq('e.fileid', 'f.fileid'))
            ->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
            ->andWhere($this->media->where($qb));
        if ($parents !== null) {
            $qb->andWhere($qb->expr()->in('f.parent', $qb->createNamedParameter(array_map('intval', $parents), IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $result = $qb->executeQuery();
        $rows = [];
        $groups = [];
        $maxId = 0;
        while (($r = $result->fetch()) !== false) {
            $id = (int)$r['fileid'];
            $maxId = max($maxId, $id);
            $mime = (string)$r['mimetype'];
            if (!LibraryService::showable($mime)) {
                continue;
            }
            $video = str_starts_with($mime, 'video/');
            $taken = $r['taken'] !== null ? (int)$r['taken'] : ($r['exif_taken'] !== null ? (int)$r['exif_taken'] : (int)$r['mtime']);
            $noLoc = (int)($r['no_location'] ?? 0) === 1;
            if ($noLoc) {
                $lat = $lon = null;
            } elseif ($r['lat'] !== null && $r['lon'] !== null) {
                [$lat, $lon] = [(float)$r['lat'], (float)$r['lon']];
            } elseif ($r['exif_lat'] !== null && $r['exif_lon'] !== null) {
                [$lat, $lon] = [(float)$r['exif_lat'], (float)$r['exif_lon']];
            } else {
                $lat = $lon = null;
            }
            // Same as before: "located" also counts a location whose other half is missing.
            $located = !$noLoc && ($r['lat'] !== null || $r['exif_lat'] !== null);
            $edited = $r['e_fileid'] !== null && ($r['taken'] !== null || $r['lat'] !== null || $noLoc);
            $flags = ($video ? LibraryService::F_VIDEO : 0) | ((int)($r['archived'] ?? 0) === 1 ? LibraryService::F_ARCHIVED : 0)
                | ($located ? LibraryService::F_LOCATED : 0) | ($edited ? LibraryService::F_EDITED : 0)
                | (!$video && LibraryService::isScreenshot((string)$r['name'], (string)$r['path'], (int)($r['exif_screenshot'] ?? 0) === 1) ? LibraryService::F_SCREENSHOT : 0);
            [$place, $country] = $lat !== null ? $this->placeOf($lat, $lon) : [null, null];
            $rows[$id] = ['fileid' => $id, 'parent' => (int)$r['parent'], 'taken' => $taken, 'flags' => $flags, 'lat' => $lat, 'lon' => $lon, 'place' => $place, 'country' => $country];
            $gk = $r['parent'] . '|' . LivePhotoService::stem((string)$r['name']);
            $kind = $video ? 'v' : 'i';
            $groups[$gk][$kind] = isset($groups[$gk][$kind]) ? -1 : $id;
        }
        $result->closeCursor();
        // Live Photos: exactly one photo and one video with the same name -> hide the video.
        foreach ($groups as $g) {
            if (($g['i'] ?? 0) > 0 && ($g['v'] ?? 0) > 0) {
                unset($rows[$g['v']]);
                if (isset($rows[$g['i']])) {
                    $rows[$g['i']]['flags'] |= LibraryService::F_LIVE;
                }
            }
        }
        return [$rows, $maxId];
    }

    private function insertRows(string $userId, array $rows): void {
        foreach ($rows as $r) {
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::TABLE)->values([
                'fileid' => $qb->createNamedParameter($r['fileid'], IQueryBuilder::PARAM_INT),
                'user_id' => $qb->createNamedParameter($userId),
                'parent' => $qb->createNamedParameter($r['parent'], IQueryBuilder::PARAM_INT),
                'taken' => $qb->createNamedParameter($r['taken'], IQueryBuilder::PARAM_INT),
                'flags' => $qb->createNamedParameter($r['flags'], IQueryBuilder::PARAM_INT),
                'lat' => $qb->createNamedParameter($r['lat'], $r['lat'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                'lon' => $qb->createNamedParameter($r['lon'], $r['lon'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                'place' => $qb->createNamedParameter($r['place'], $r['place'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                'country' => $qb->createNamedParameter($r['country'], $r['country'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
            ])->executeStatement();
        }
    }

    // ------------------------------------------------------------------- state

    private function state(string $userId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::STATE)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $r = $qb->executeQuery()->fetch();
        if ($r === false) {
            return null;
        }
        foreach (['storage', 'format', 'change_id', 'max_fileid', 'places_built', 'checked_at', 'built_at'] as $k) {
            $r[$k] = (int)$r[$k];
        }
        return $r;
    }

    private function saveState(string $userId, array $values): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::STATE);
        foreach ($values as $k => $v) {
            $qb->set($k, $qb->createNamedParameter((int)$v, IQueryBuilder::PARAM_INT));
        }
        $qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
    }
}
