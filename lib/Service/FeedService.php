<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * GET /api/v1/media: a paged, per-user feed of photos and videos under a root folder.
 * No cursor -> snapshot ordered by fileId; then changes from the change log.
 * See the "NextSync media feed - API contract (v1)" project doc.
 */
class FeedService {
    public const VERSION = 1;
    /**
     * What each item carries. Raised when items gain a field (2: `country`), so phones with a
     * cursor from before get `reset: true` once and re-read their items with the new field.
     */
    public const ITEMS = 2;
    public const PAGE_MAX = 5000;
    public const PAGE_DEFAULT = 2000;

    public function __construct(
        private IDBConnection $db,
        private MediaTypes $media,
        private IRootFolder $rootFolder,
        private IUserMountCache $mountCache,
        private IUserManager $userManager,
        private PlaceFinder $places,
        private LivePhotoService $livePhotos,
        private ChangeLogService $changes,
        private ITimeFactory $time,
        private BlurhashService $blurhash,
        private FavoritesService $favorites,
    ) {
    }

    /**
     * @throws FeedException
     */
    public function page(string $userId, string $root, ?string $cursor, int $limit): array {
        if (!self::validRoot($root)) {
            throw new FeedException('Bad root: use a folder path relative to your files, without leading or trailing "/"', Http::STATUS_BAD_REQUEST);
        }
        if ($limit < 1 || $limit > self::PAGE_MAX) {
            throw new FeedException('limit must be 1-' . self::PAGE_MAX, Http::STATUS_BAD_REQUEST);
        }
        $userFolder = $this->rootFolder->getUserFolder($userId);
        try {
            $rootNode = $root === '' ? $userFolder : $userFolder->get($root);
        } catch (NotFoundException $e) {
            throw new FeedException('Root folder not found', Http::STATUS_NOT_FOUND);
        }
        if (!($rootNode instanceof Folder)) {
            throw new FeedException('Root is not a folder', Http::STATUS_BAD_REQUEST);
        }

        $state = null;
        if ($cursor !== null && $cursor !== '') {
            $state = $this->decodeCursor($cursor);
            if ($this->isStale($state, $root)) {
                return ['cursor' => null, 'more' => false, 'reset' => true, 'items' => [], 'deleted' => []];
            }
        }

        // Root itself on someone else's storage (a share, group folder, external storage):
        // nothing of the user's own to list; tell the client to list it with PROPFIND.
        $homeStorage = (int)$userFolder->getStorage()->getCache()->getNumericStorageId();
        $rootStorage = (int)$rootNode->getStorage()->getCache()->getNumericStorageId();
        $rootInternal = $root === '' ? 'files' : (string)$rootNode->getInternalPath();
        $ownRoot = $rootStorage === $homeStorage && str_starts_with($rootInternal . '/', 'files/');

        $mounts = $ownRoot ? $this->mounts($userId, $root, $homeStorage) : [$root];
        $mountsHash = substr(sha1(json_encode($mounts)), 0, 12);

        if ($state === null || $state['p'] === 's') {
            return $this->snapshotPage($userId, $root, $ownRoot, $homeStorage, $rootInternal, $state, $limit, $mounts, $mountsHash);
        }
        return $this->changesPage($userId, $root, $ownRoot, $state, $limit, $mounts, $mountsHash);
    }

    // ------------------------------------------------------------------- snapshot

    private function snapshotPage(string $userId, string $root, bool $ownRoot, int $storage, string $rootInternal,
        ?array $state, int $limit, array $mounts, string $mountsHash): array {
        $first = $state === null;
        $startChange = $first ? $this->changes->maxId() : (int)$state['c'];
        $afterFileId = $first ? 0 : (int)$state['f'];

        $rows = $ownRoot ? $this->snapshotRows($storage, $rootInternal, $afterFileId, $limit + 1) : [];
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $next = $more
            ? ['p' => 's', 'f' => (int)end($rows)['fileid'], 'c' => $startChange]
            : ['p' => 'c', 'c' => $startChange];
        $next['m'] = $mountsHash;

        $out = [
            'cursor' => $this->encodeCursor($root, $next),
            'more' => $more,
            'reset' => false,
            'items' => $this->buildItems($rows, $userId),
            'deleted' => [],
        ];
        if ($first) {
            $out['mounts'] = $mounts;
        }
        return $out;
    }

    /** The user's own photos/videos under the root, from the file cache, ordered by fileId. */
    private function snapshotRows(int $storage, string $rootInternal, int $afterFileId, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.path', 'f.size', 'f.mtime', 'f.etag', 'f.parent', 'f.name', 'm.mimetype')
            ->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gt('f.fileid', $qb->createNamedParameter($afterFileId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter($this->db->escapeLikeParameter($rootInternal) . '/%')))
            ->andWhere($this->media->where($qb))
            ->orderBy('f.fileid', 'ASC')
            ->setMaxResults($limit);
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    // ------------------------------------------------------------------- changes

    private function changesPage(string $userId, string $root, bool $ownRoot, array $state, int $limit,
        array $mounts, string $mountsHash): array {
        $entries = $this->changes->read($userId, (int)$state['c'], $limit + 1);
        $more = count($entries) > $limit;
        $entries = array_slice($entries, 0, $limit);
        $lastId = $entries === [] ? (int)$state['c'] : end($entries)['id'];

        // Per file: was it (or is it) under root according to the log, and in what order did it appear.
        $order = [];
        $touchedPath = [];
        foreach ($entries as $e) {
            $id = $e['fileid'];
            if (!isset($order[$id])) {
                $order[$id] = count($order);
            }
            foreach ([$e['path'], $e['old_path']] as $p) {
                if ($p !== null && self::under($p, $root)) {
                    $touchedPath[$id] = $p;
                }
            }
        }

        // Every outcome comes from the file's state now, so replaying a page is idempotent.
        $current = $ownRoot ? $this->currentRows(array_keys($order), $userId, $root) : [];
        $itemRows = [];
        $deleted = [];
        foreach (array_keys($order) as $id) {
            if (isset($current[$id])) {
                $itemRows[] = $current[$id];
            } elseif (isset($touchedPath[$id])) {
                $deleted[] = ['fileId' => $id, 'path' => $touchedPath[$id]];
            }
        }

        $out = [
            'cursor' => $this->encodeCursor($root, ['p' => 'c', 'c' => $lastId, 'm' => $mountsHash]),
            'more' => $more,
            'reset' => false,
            'items' => $this->buildItems($itemRows, $userId),
            'deleted' => $deleted,
        ];
        if (($state['m'] ?? '') !== $mountsHash) {
            $out['mounts'] = $mounts;
        }
        return $out;
    }

    /** Current file-cache rows for files that are this user's own photos/videos under root. */
    private function currentRows(array $fileIds, string $userId, string $root): array {
        $out = [];
        foreach (array_chunk($fileIds, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.fileid', 'f.path', 'f.size', 'f.mtime', 'f.etag', 'f.parent', 'f.name', 'm.mimetype', 's.id')
                ->from('filecache', 'f')
                ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
                ->where($qb->expr()->in('f.fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $rel = ChangeLogService::relativePath((string)$row['path']);
                if (HashService::ownerFromStorageId((string)$row['id']) === $userId
                    && $rel !== null && self::under($rel, $root) && HashService::isMedia((string)$row['mimetype'])) {
                    $out[(int)$row['fileid']] = $row;
                }
            }
            $result->closeCursor();
        }
        return $out;
    }

    // ------------------------------------------------------------------- items

    /**
     * File-cache rows -> feed items. Everything comes from NextSync's own reading of the files:
     * sha1, location, date taken and size from our table, the place name from the offline
     * GeoNames list, the Live Photo partner from file names.
     */
    private function buildItems(array $rows, string $userId): array {
        if ($rows === []) {
            return [];
        }
        // The user's Nextcloud stars (favorites), the same as Files and the web app's heart.
        $stars = $this->favorites->ids($userId);
        $ids = array_map(static fn ($r) => (int)$r['fileid'], $rows);
        $own = $this->hashes($ids);
        $edits = $this->edits($ids);
        $peers = $this->livePhotos->peers($rows);
        $mimes = [];
        foreach ($rows as $r) {
            $mimes[(int)$r['fileid']] = (string)$r['mimetype'];
        }
        // Nextcloud's own blurhash (images only; our stored copy if Nextcloud's isn't saved yet).
        $blur = $this->blurhash->forFiles($mimes, array_map(static fn ($h) => $h['blurhash'] ?? null, $own));
        $items = [];
        foreach ($rows as $r) {
            $id = (int)$r['fileid'];
            $h = $own[$id] ?? [];
            $lat = $h['lat'] ?? null;
            $lon = $h['lon'] ?? null;
            $taken = $h['taken'] ?? null;
            // Corrections made in the web app win over what the file says.
            $e = $edits[$id] ?? null;
            if ($e !== null) {
                if ($e['taken'] !== null) {
                    $taken = (int)$e['taken'];
                }
                if ((int)$e['no_location'] === 1) {
                    $lat = $lon = null;
                } elseif ($e['lat'] !== null && $e['lon'] !== null) {
                    $lat = (float)$e['lat'];
                    $lon = (float)$e['lon'];
                }
            }
            $items[] = [
                'fileId' => $id,
                'path' => (string)ChangeLogService::relativePath((string)$r['path']),
                'size' => (int)$r['size'],
                'mtime' => (int)$r['mtime'],
                'etag' => (string)$r['etag'],
                'mime' => (string)$r['mimetype'],
                'sha1' => $h['sha1'] ?? null,
                'taken' => $taken,
                'lat' => $lat,
                'lon' => $lon,
                'place' => $this->places->find($lat, $lon),
                'country' => $this->places->country($lat, $lon),
                'width' => $h['width'] ?? null,
                'height' => $h['height'] ?? null,
                'livePhotoPeer' => $peers[$id] ?? null,
                'blurhash' => $blur[$id] ?? null,
                'archived' => $e !== null && (int)$e['archived'] === 1,
                'favorite' => isset($stars[$id]),
            ];
        }
        return $items;
    }

    /**
     * Our own reading of each file.
     * @return array<int, array{sha1:?string, lat:?float, lon:?float, taken:?int, width:?int, height:?int}>
     */
    private function hashes(array $ids): array {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'sha1', 'exif_lat', 'exif_lon', 'exif_taken', 'width', 'height', 'blurhash')->from(HashService::TABLE)
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $lat = $row['exif_lat'] === null ? null : (float)$row['exif_lat'];
                $lon = $row['exif_lon'] === null ? null : (float)$row['exif_lon'];
                $out[(int)$row['fileid']] = [
                    'sha1' => (string)$row['sha1'] === '' ? null : (string)$row['sha1'],
                    'lat' => $lat !== null && $lon !== null ? $lat : null,
                    'lon' => $lat !== null && $lon !== null ? $lon : null,
                    'taken' => $row['exif_taken'] === null ? null : (int)$row['exif_taken'],
                    'width' => $row['width'] === null ? null : (int)$row['width'],
                    'height' => $row['height'] === null ? null : (int)$row['height'],
                    'blurhash' => $row['blurhash'] === null ? null : (string)$row['blurhash'],
                ];
            }
            $result->closeCursor();
        }
        return $out;
    }

    /** Dates, locations and archive state set in the web app (nextsync_edits), by file id. */
    private function edits(array $ids): array {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'taken', 'lat', 'lon', 'no_location', 'archived')->from(LibraryService::EDITS)
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $out[(int)$row['fileid']] = $row;
            }
            $result->closeCursor();
        }
        return $out;
    }

    // ------------------------------------------------------------------- mounts

    /**
     * Folders under root that are not the user's own storage (incoming shares, group folders,
     * external storage). v1 doesn't list their contents.
     */
    private function mounts(string $userId, string $root, int $homeStorage): array {
        $user = $this->userManager->get($userId);
        if ($user === null) {
            return [];
        }
        $prefix = '/' . $userId . '/files/' . ($root === '' ? '' : $root . '/');
        $out = [];
        foreach ($this->mountCache->getMountsForUser($user) as $mount) {
            $mp = $mount->getMountPoint();
            if ((int)$mount->getStorageId() === $homeStorage || !str_starts_with($mp, $prefix)) {
                continue;
            }
            $rel = trim(substr($mp, strlen('/' . $userId . '/files/')), '/');
            if ($rel !== '') {
                $out[] = $rel;
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    // ------------------------------------------------------------------- cursor

    private function encodeCursor(string $root, array $state): string {
        $state += ['v' => self::VERSION, 'i' => self::ITEMS, 'e' => $this->changes->epoch(), 'r' => self::rootKey($root), 't' => $this->time->getTime()];
        return rtrim(strtr(base64_encode((string)json_encode($state)), '+/', '-_'), '=');
    }

    /** @throws FeedException */
    private function decodeCursor(string $cursor): array {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $s = $json === false ? null : json_decode($json, true);
        if (!is_array($s) || ($s['v'] ?? null) !== self::VERSION || !in_array($s['p'] ?? null, ['s', 'c'], true)
            || !is_int($s['c'] ?? null) || !is_int($s['t'] ?? null) || !is_string($s['e'] ?? null) || !is_string($s['r'] ?? null)
            || ($s['p'] === 's' && !is_int($s['f'] ?? null))) {
            throw new FeedException('Bad cursor', Http::STATUS_BAD_REQUEST);
        }
        return $s;
    }

    /** Different root, change log recreated, too old, or entries after it already pruned. */
    private function isStale(array $s, string $root): bool {
        return (int)($s['i'] ?? 1) < self::ITEMS
            || $s['r'] !== self::rootKey($root)
            || $s['e'] !== $this->changes->epoch()
            || $s['t'] < $this->time->getTime() - ChangeLogService::RETENTION_DAYS * 86400
            || $s['c'] < $this->changes->prunedUpTo();
    }

    private static function rootKey(string $root): string {
        return substr(sha1($root), 0, 12);
    }

    // ------------------------------------------------------------------- helpers

    public static function validRoot(string $root): bool {
        if ($root === '') {
            return true;
        }
        if (str_starts_with($root, '/') || str_ends_with($root, '/') || str_contains($root, '\\') || str_contains($root, "\0")) {
            return false;
        }
        foreach (explode('/', $root) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
    }

    public static function under(string $path, string $root): bool {
        return $root === '' || str_starts_with($path, $root . '/');
    }
}
