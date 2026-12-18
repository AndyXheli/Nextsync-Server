<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * The web app's view of a user's photos and videos: their own folder only (no external storage,
 * group folders or shares), newest first, by date taken.
 *
 * Every view is built from one per-user index: [fileId, date, parent, flags] for each photo and
 * video, cached until anything changes. Dates and locations the user corrected (nextsync_edits)
 * win over what was read from the file; files are never rewritten.
 */
class LibraryService {
    public const EDITS = 'nextsync_edits';
    public const PAGE_MAX = 1000;
    public const ITEMS_MAX = 1000;
    public const EDIT_MAX = 5000;

    // Index entry flags
    public const F_ARCHIVED = 1;
    public const F_VIDEO = 2;
    public const F_LIVE = 4;
    public const F_LOCATED = 8;
    public const F_EDITED = 16;
    /** Bump when what the index holds changes, so cached copies are rebuilt. */
    private const INDEX_FORMAT = 2;

    private const IDX = 0;
    private const TS = 1;
    private const PARENT = 2;
    private const FLAGS = 3;

    private ?ICache $cache;
    /** @var array<string, array> */
    private array $memo = [];
    /** @var array<string, int> */
    private array $memoChanges = [];

    public function __construct(
        private IDBConnection $db,
        private MediaTypes $media,
        private FavoritesService $favorites,
        private IRootFolder $rootFolder,
        private IConfig $config,
        private ITimeFactory $time,
        private PlaceFinder $places,
        private PlaceListService $placeList,
        private LivePhotoService $livePhotos,
        private ChangeLogService $changes,
        private BlurhashService $blurhash,
        private MediaIndexService $mediaIndex,
        ICacheFactory $cacheFactory,
    ) {
        $this->cache = $cacheFactory->isLocalCacheAvailable() ? $cacheFactory->createLocal('nextsync-lib') : null;
    }

    // ------------------------------------------------------------------- index

    /** Numeric id of the user's own home storage, or null if they have none. */
    public function homeStorage(string $userId): ?int {
        if (array_key_exists($userId, $this->homeMemo)) {
            return $this->homeMemo[$userId];
        }
        return $this->homeMemo[$userId] = $this->findHomeStorage($userId);
    }

    /** @var array<string, ?int> */
    private array $homeMemo = [];

    private function findHomeStorage(string $userId): ?int {
        try {
            $storage = $this->rootFolder->getUserFolder($userId)->getStorage();
            if (HashService::ownerFromStorageId((string)$storage->getId()) !== $userId) {
                return null;
            }
            return (int)$storage->getCache()->getNumericStorageId();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Every photo and video in the user's own folder: list of [fileId, date, parentId, flags],
     * newest first. The video half of a Live Photo is left out (it plays with its photo).
     */
    public function index(string $userId): array {
        $storage = $this->homeStorage($userId);
        if ($storage === null) {
            return [];
        }
        // The library table, once it's ready for this user: one query, kept up to date.
        $tableVersion = $this->mediaIndex->sync($userId, $storage);
        if ($tableVersion !== null) {
            $key = 'tbl:' . $userId . ':' . $tableVersion;
            if (!isset($this->memo[$key])) {
                $cached = $this->cache?->get($key);
                if (is_string($cached)) {
                    $this->memo[$key] = $this->unpack($cached);
                } else {
                    $this->memo[$key] = $this->mediaIndex->entries($userId);
                    $this->cache?->set($key, $this->pack($this->memo[$key]), 86400);
                }
            }
            return $this->memo[$key];
        }
        $version = self::INDEX_FORMAT . ':' . $this->changesVersion($userId) . ':' . $this->editsVersion($userId);
        $key = $userId . ':' . $storage;
        if (isset($this->memo[$key]) && $this->memo[$key]['v'] === $version) {
            return $this->memo[$key]['e'];
        }
        $cached = $this->cache?->get('idx:' . $key);
        if (is_array($cached) && ($cached['v'] ?? null) === $version) {
            $entries = $this->unpack($cached['e']);
        } else {
            $entries = $this->buildIndex($storage);
            $this->cache?->set('idx:' . $key, ['v' => $version, 'e' => $this->pack($entries)], 86400);
        }
        $this->memo[$key] = ['v' => $version, 'e' => $entries];
        return $entries;
    }

    /**
     * Changes to this user's own files only (every change is logged for the file's owner), so
     * another user's upload doesn't make this user's index rebuild. Once per request.
     */
    private function changesVersion(string $userId): int {
        return $this->memoChanges[$userId] ??= $this->changes->maxIdFor($userId);
    }

    private function buildIndex(int $storage): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.parent', 'f.name', 'f.mtime', 'm.mimetype', 'h.exif_taken', 'h.exif_lat', 'e.taken', 'e.archived', 'e.lat', 'e.no_location')
            ->selectAlias('e.fileid', 'e_fileid')
            ->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->leftJoin('f', HashService::TABLE, 'h', $qb->expr()->eq('h.fileid', 'f.fileid'))
            ->leftJoin('f', self::EDITS, 'e', $qb->expr()->eq('e.fileid', 'f.fileid'))
            ->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
            ->andWhere($this->media->where($qb));
        $result = $qb->executeQuery();
        $rows = [];
        $groups = [];
        while (($r = $result->fetch()) !== false) {
            $mime = (string)$r['mimetype'];
            if (!self::showable($mime)) {
                continue;
            }
            $id = (int)$r['fileid'];
            $video = str_starts_with($mime, 'video/');
            $ts = $r['taken'] !== null ? (int)$r['taken'] : ($r['exif_taken'] !== null ? (int)$r['exif_taken'] : (int)$r['mtime']);
            $noLoc = (int)($r['no_location'] ?? 0) === 1;
            $located = !$noLoc && ($r['lat'] !== null || $r['exif_lat'] !== null);
            $edited = $r['e_fileid'] !== null && ($r['taken'] !== null || $r['lat'] !== null || $noLoc);
            $flags = ($video ? self::F_VIDEO : 0) | ((int)($r['archived'] ?? 0) === 1 ? self::F_ARCHIVED : 0)
                | ($located ? self::F_LOCATED : 0) | ($edited ? self::F_EDITED : 0);
            $rows[$id] = [$id, $ts, (int)$r['parent'], $flags];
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
                    $rows[$g['i']][self::FLAGS] |= self::F_LIVE;
                }
            }
        }
        $entries = array_values($rows);
        usort($entries, static fn ($a, $b) => [$b[self::TS], $b[self::IDX]] <=> [$a[self::TS], $a[self::IDX]]);
        return $entries;
    }

    /** Image types a browser can show through Nextcloud's previews; icons and vector art are left out. */
    public static function showable(string $mime): bool {
        if (str_starts_with($mime, 'video/')) {
            return true;
        }
        return str_starts_with($mime, 'image/') && !in_array($mime, ['image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon'], true);
    }

    private function editsVersion(string $userId): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->selectAlias($qb->func()->max('updated_at'), 'm')
            ->from(self::EDITS)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $row = $qb->executeQuery()->fetch();
        return ($row['n'] ?? 0) . '.' . ($row['m'] ?? 0);
    }

    private function pack(array $entries): string {
        $flat = [];
        foreach ($entries as $e) {
            array_push($flat, $e[0], $e[1], $e[2], $e[3]);
        }
        return pack('q*', ...$flat);
    }

    private function unpack(string $bin): array {
        if ($bin === '') {
            return [];
        }
        $flat = array_values(unpack('q*', $bin));
        return array_chunk($flat, 4);
    }

    // ------------------------------------------------------------------- views

    /**
     * Entries for a view of $userId's library. Views:
     *   timeline, archive, videos, folder:<fileId>, person:<id>, tag:<id>
     * (Albums: see AlbumService, which filters its owner's index.)
     * @throws FeedException
     */
    public function viewEntries(string $userId, string $view): array {
        $entries = $this->index($userId);
        [$kind, $arg] = array_pad(explode(':', $view, 2), 2, '');
        switch ($kind) {
            case 'timeline':
                return array_values(array_filter($entries, static fn ($e) => ($e[self::FLAGS] & self::F_ARCHIVED) === 0));
            case 'archive':
                return array_values(array_filter($entries, static fn ($e) => ($e[self::FLAGS] & self::F_ARCHIVED) !== 0));
            case 'videos':
                return array_values(array_filter($entries, static fn ($e) => ($e[self::FLAGS] & (self::F_VIDEO | self::F_ARCHIVED)) === self::F_VIDEO));
            case 'bounds':
                $b = self::parseBounds($arg);
                $inside = [];
                foreach ($this->mapPoints($userId) as [$id, $lat, $lon]) {
                    if (self::inBounds($b, $lat, $lon)) {
                        $inside[$id] = true;
                    }
                }
                return array_values(array_filter($entries, static fn ($e) => isset($inside[$e[self::IDX]]) && ($e[self::FLAGS] & self::F_ARCHIVED) === 0));
            case 'folder':
                if (!ctype_digit($arg)) {
                    throw new FeedException('Bad folder', Http::STATUS_BAD_REQUEST);
                }
                $parent = (int)$arg;
                return array_values(array_filter($entries, static fn ($e) => $e[self::PARENT] === $parent));
            default:
                throw new FeedException('Unknown view', Http::STATUS_BAD_REQUEST);
        }
    }

    /** Keep only entries whose file id is in $ids (order of the index). */
    public static function onlyIds(array $entries, array $ids): array {
        $set = array_flip(array_map('intval', $ids));
        return array_values(array_filter($entries, static fn ($e) => isset($set[$e[self::IDX]])));
    }

    /**
     * [[day, count], ...] newest first, days in the viewer's time zone.
     */
    public function days(array $entries, string $tz): array {
        $zone = $this->zone($tz);
        $dt = new \DateTime('@0');
        $dt->setTimezone($zone);
        $out = [];
        $last = null;
        foreach ($entries as $e) {
            $dt->setTimestamp($e[self::TS]);
            $day = $dt->format('Y-m-d');
            if ($day === $last) {
                $out[count($out) - 1][1]++;
            } else {
                $out[] = [$day, 1];
                $last = $day;
            }
        }
        return $out;
    }

    public function page(array $entries, int $offset, int $limit, ?string $viewer, bool $public = false): array {
        if ($offset < 0 || $limit < 1 || $limit > self::PAGE_MAX) {
            throw new FeedException('offset must be 0 or more and limit 1-' . self::PAGE_MAX, Http::STATUS_BAD_REQUEST);
        }
        $slice = array_slice($entries, $offset, $limit);
        $items = $this->items(array_map(static fn ($e) => $e[self::IDX], $slice), $viewer, $public);
        return ['total' => count($entries), 'offset' => $offset, 'items' => $items];
    }

    public function zone(string $tz): \DateTimeZone {
        try {
            return new \DateTimeZone($tz === '' ? 'UTC' : $tz);
        } catch (\Throwable $e) {
            throw new FeedException('Unknown time zone', Http::STATUS_BAD_REQUEST);
        }
    }

    public function userZone(string $userId): string {
        return $this->config->getUserValue($userId, 'core', 'timezone', 'UTC') ?: 'UTC';
    }

    /**
     * Narrow entries by filter words (comma separated): photos, videos, live, located,
     * unlocated, edited; and by date (from/to, Unix seconds, inclusive; 0 = open).
     * @throws FeedException
     */
    public static function filter(array $entries, string $filter, int $from = 0, int $to = 0): array {
        $want = 0;
        $not = 0;
        foreach (array_filter(explode(',', $filter)) as $word) {
            switch (trim($word)) {
                case 'photos': $not |= self::F_VIDEO; break;
                case 'videos': $want |= self::F_VIDEO; break;
                case 'live': $want |= self::F_LIVE; break;
                case 'located': $want |= self::F_LOCATED; break;
                case 'unlocated': $not |= self::F_LOCATED; break;
                case 'edited': $want |= self::F_EDITED; break;
                case '': break;
                default: throw new FeedException('Unknown filter: ' . $word, Http::STATUS_BAD_REQUEST);
            }
        }
        if ($want === 0 && $not === 0 && $from <= 0 && $to <= 0) {
            return $entries;
        }
        return array_values(array_filter($entries, static fn ($e) => ($e[self::FLAGS] & $want) === $want
            && ($e[self::FLAGS] & $not) === 0
            && ($from <= 0 || $e[self::TS] >= $from)
            && ($to <= 0 || $e[self::TS] <= $to)));
    }

    /**
     * Place of every timeline photo that has a location: [fileId => [name, country]] (country:
     * two-letter code, '' if unknown). Built from the same offline town list as the feed; cached
     * with the index.
     */
    public function placeMap(string $userId): array {
        $storage = $this->homeStorage($userId);
        $tableVersion = $storage === null ? null : $this->mediaIndex->sync($userId, $storage);
        if ($tableVersion !== null) {
            return $this->memo['tplaces:' . $userId . ':' . $tableVersion] ??= $this->mediaIndex->placeMap($userId);
        }
        $key = 'places2:' . $userId . ':' . self::INDEX_FORMAT . ':' . $this->changesVersion($userId) . ':' . $this->editsVersion($userId) . ':' . ($this->placeList->info()['built'] ?? 0);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $cached = $this->cache?->get($key);
        if (is_array($cached)) {
            return $this->memo[$key] = $cached;
        }
        $out = [];
        foreach ($this->mapPoints($userId) as [$id, $lat, $lon]) {
            // Neighbouring photos share a lookup (about 1 km cells).
            $place = $this->places->findPlace(round($lat, 2), round($lon, 2));
            if ($place !== null && $place[0] !== '') {
                $out[$id] = [$place[0], $place[1]];
            }
        }
        $this->cache?->set($key, $out, 86400);
        return $this->memo[$key] = $out;
    }

    /**
     * [{name, country, count, cover, lat, lon}] most photos first. Towns with the same name in
     * different countries are separate places. country: two-letter code or null.
     */
    public function placesList(string $userId): array {
        $map = $this->placeMap($userId);
        $pos = [];
        foreach ($this->viewEntries($userId, 'timeline') as $i => $e) {
            $pos[$e[self::IDX]] = $i;
        }
        $coords = [];
        foreach ($this->mapPoints($userId) as [$id, $lat, $lon]) {
            $coords[$id] = [$lat, $lon];
        }
        $places = [];
        foreach ($map as $id => [$name, $cc]) {
            if (!isset($pos[$id])) {
                continue;
            }
            $p = &$places[$name . "\t" . $cc];
            if ($p === null) {
                $p = ['name' => $name, 'country' => $cc === '' ? null : $cc, 'count' => 0, 'best' => PHP_INT_MAX, 'cover' => null, 'lat' => 0.0, 'lon' => 0.0];
            }
            $p['count']++;
            if ($pos[$id] < $p['best']) {
                $p['best'] = $pos[$id];
                $p['cover'] = $id;
                [$p['lat'], $p['lon']] = $coords[$id] ?? [0.0, 0.0];
            }
            unset($p);
        }
        $out = array_map(static fn ($p) => ['name' => $p['name'], 'country' => $p['country'], 'count' => $p['count'], 'cover' => $p['cover'], 'lat' => $p['lat'], 'lon' => $p['lon']], array_values($places));
        usort($out, static fn ($a, $b) => $b['count'] <=> $a['count'] ?: strnatcasecmp($a['name'], $b['name']) ?: strcmp((string)$a['country'], (string)$b['country']));
        return $out;
    }

    /**
     * [{code, count, places, cover, lat, lon}] countries of the user's places, most photos first
     * (cover: the newest photo; lat/lon: the busiest town's). Photos whose town has no country
     * aren't counted.
     */
    public function countriesList(string $userId): array {
        $out = [];
        foreach ($this->placesList($userId) as $p) {
            if ($p['country'] === null) {
                continue;
            }
            $c = &$out[$p['country']];
            if ($c === null) {
                // Places come most photos first, so the first town is the busiest.
                $c = ['code' => $p['country'], 'count' => 0, 'places' => 0, 'cover' => null, 'best' => null, 'lat' => $p['lat'], 'lon' => $p['lon']];
            }
            $c['count'] += $p['count'];
            $c['places']++;
            unset($c);
        }
        // Cover: the country's newest photo (the timeline is newest first).
        $want = [];
        foreach ($this->placeMap($userId) as $id => [, $cc]) {
            if ($cc !== '' && isset($out[$cc])) {
                $want[$id] = $cc;
            }
        }
        foreach ($this->viewEntries($userId, 'timeline') as $e) {
            $cc = $want[$e[self::IDX]] ?? null;
            if ($cc !== null && $out[$cc]['cover'] === null) {
                $out[$cc]['cover'] = $e[self::IDX];
            }
        }
        $out = array_map(static fn ($c) => ['code' => $c['code'], 'count' => $c['count'], 'places' => $c['places'], 'cover' => $c['cover'], 'lat' => $c['lat'], 'lon' => $c['lon']], array_values($out));
        usort($out, static fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['code'], $b['code']));
        return $out;
    }

    /** Files in a country (two-letter code). */
    public function countryFiles(string $userId, string $code): array {
        $code = strtoupper($code);
        return array_keys(array_filter($this->placeMap($userId), static fn ($p) => $p[1] === $code));
    }

    /**
     * Country names to match a search against: the name in the user's language and in English
     * (needs PHP's intl extension; without it only the two-letter code matches).
     * @return array<string, list<string>> code => lower-case names
     */
    public function countryNames(string $userId, array $codes): array {
        $lang = (string)$this->config->getUserValue($userId, 'core', 'lang', 'en');
        $out = [];
        foreach ($codes as $cc) {
            $names = [mb_strtolower($cc)];
            if (class_exists(\Locale::class)) {
                foreach (array_unique([$lang, 'en']) as $l) {
                    $n = \Locale::getDisplayRegion('und-' . $cc, $l);
                    if (is_string($n) && $n !== '' && $n !== $cc) {
                        $names[] = mb_strtolower($n);
                    }
                }
            }
            $out[$cc] = array_values(array_unique($names));
        }
        return $out;
    }

    /** Codes of countries whose name (or code) contains $q. */
    public function countriesMatching(string $userId, string $q): array {
        $n = mb_strtolower(trim($q));
        $codes = array_map(static fn ($c) => $c['code'], $this->countriesList($userId));
        $hit = [];
        foreach ($this->countryNames($userId, $codes) as $cc => $names) {
            foreach ($names as $name) {
                // The bare code only matches exactly ("us", not every word containing "us").
                if ($name === mb_strtolower($cc) ? $n === $name : str_contains($name, $n)) {
                    $hit[] = $cc;
                    break;
                }
            }
        }
        return $hit;
    }

    /** File ids taken in this place (timeline only). */
    public function placeFiles(string $userId, string $name, ?string $country = null): array {
        $country = $country === null ? null : strtoupper($country);
        return array_keys(array_filter($this->placeMap($userId), static fn ($p) => $p[0] === $name && ($country === null || $p[1] === $country)));
    }

    /**
     * Search the user's own photos by file or folder name and by place. (People, tags and albums
     * are added by the controller.) @return int[] file ids
     */
    public function searchFiles(string $userId, string $q): array {
        $q = trim($q);
        $storage = $this->homeStorage($userId);
        if ($q === '' || $storage === null) {
            return [];
        }
        $ids = [];
        $like = '%' . $this->db->escapeLikeParameter($q) . '%';
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid')->from('filecache', 'f')
            ->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
            ->andWhere($this->media->where($qb))
            ->andWhere($qb->expr()->iLike('f.path', $qb->createNamedParameter($like)));
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $ids[(int)$id] = true;
        }
        $result->closeCursor();
        $needle = mb_strtolower($q);
        $countries = array_flip($this->countriesMatching($userId, $q));
        foreach ($this->placeMap($userId) as $id => [$name, $cc]) {
            if (str_contains(mb_strtolower($name), $needle) || isset($countries[$cc])) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    // ------------------------------------------------------------------- items

    /**
     * Details for these files, in the order given. $viewer: who is looking (null for a public
     * link). Paths are only included for the viewer's own files.
     * @param int[] $ids
     */
    public function items(array $ids, ?string $viewer, bool $public = false): array {
        if ($ids === []) {
            return [];
        }
        $rows = $this->detailRows($ids);
        $peers = $this->livePhotos->peers(array_values($rows));
        $mimes = [];
        foreach ($rows as $id => $r) {
            $mimes[$id] = (string)$r['mimetype'];
        }
        $blur = $this->blurhash->forFiles($mimes, array_map(static fn ($r) => $r['blurhash'] === null ? null : (string)$r['blurhash'], $rows));
        // The viewer's own stars (only for their own files).
        $stars = $viewer !== null && !$public ? $this->favorites->ids($viewer) : [];
        $out = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if (!isset($rows[$id])) {
                continue;
            }
            $r = $rows[$id];
            $owner = (string)$r['owner'];
            $own = $viewer !== null && $owner === $viewer;
            $m = self::effective($r);
            if ($public) {
                // People with a public link don't get to see where photos were taken.
                $m['lat'] = $m['lon'] = null;
            }
            $out[] = [
                'fileId' => $id,
                'name' => (string)$r['name'],
                'path' => $own ? ChangeLogService::relativePath((string)$r['path']) : null,
                'owner' => $public ? null : $owner,
                'mime' => (string)$r['mimetype'],
                'size' => (int)$r['size'],
                'mtime' => (int)$r['mtime'],
                'etag' => (string)$r['etag'],
                'taken' => $m['taken'],
                'dateSource' => $m['dateSource'],
                'lat' => $m['lat'],
                'lon' => $m['lon'],
                'place' => $this->places->find($m['lat'], $m['lon']),
                'country' => $this->places->country($m['lat'], $m['lon']),
                'width' => $r['width'] === null ? null : (int)$r['width'],
                'height' => $r['height'] === null ? null : (int)$r['height'],
                'blurhash' => $blur[$id] ?? null,
                'livePhotoPeer' => $peers[$id] ?? null,
                'archived' => (int)($r['archived'] ?? 0) === 1,
                'favorite' => $own && isset($stars[$id]),
                'edited' => $r['e_fileid'] !== null && ($r['e_taken'] !== null || $r['e_lat'] !== null || (int)$r['no_location'] === 1),
            ];
        }
        return $out;
    }

    /** filecache + our reading + the user's edits, for these file ids. */
    private function detailRows(array $ids): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.fileid', 'f.path', 'f.name', 'f.size', 'f.mtime', 'f.etag', 'f.parent', 'm.mimetype', 's.id')
                ->selectAlias('h.exif_taken', 'exif_taken')->selectAlias('h.exif_lat', 'exif_lat')->selectAlias('h.exif_lon', 'exif_lon')
                ->selectAlias('h.width', 'width')->selectAlias('h.height', 'height')->selectAlias('h.blurhash', 'blurhash')
                ->selectAlias('e.fileid', 'e_fileid')->selectAlias('e.taken', 'e_taken')->selectAlias('e.lat', 'e_lat')
                ->selectAlias('e.lon', 'e_lon')->selectAlias('e.no_location', 'no_location')->selectAlias('e.archived', 'archived')
                ->from('filecache', 'f')
                ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
                ->leftJoin('f', HashService::TABLE, 'h', $qb->expr()->eq('h.fileid', 'f.fileid'))
                ->leftJoin('f', self::EDITS, 'e', $qb->expr()->eq('e.fileid', 'f.fileid'))
                ->where($qb->expr()->in('f.fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($r = $result->fetch()) !== false) {
                $owner = HashService::ownerFromStorageId((string)$r['id']);
                if ($owner === '' || !str_starts_with((string)$r['path'], 'files/') || !self::showable((string)$r['mimetype'])) {
                    continue;
                }
                $r['owner'] = $owner;
                $out[(int)$r['fileid']] = $r;
            }
            $result->closeCursor();
        }
        return $out;
    }

    /** Date and location after the user's corrections. */
    public static function effective(array $r): array {
        if (($r['e_taken'] ?? null) !== null) {
            $taken = (int)$r['e_taken'];
            $source = 'edited';
        } elseif (($r['exif_taken'] ?? null) !== null) {
            $taken = (int)$r['exif_taken'];
            $source = 'file';
        } else {
            $taken = (int)$r['mtime'];
            $source = 'modified';
        }
        if ((int)($r['no_location'] ?? 0) === 1) {
            $lat = $lon = null;
        } elseif (($r['e_lat'] ?? null) !== null && ($r['e_lon'] ?? null) !== null) {
            $lat = (float)$r['e_lat'];
            $lon = (float)$r['e_lon'];
        } elseif (($r['exif_lat'] ?? null) !== null && ($r['exif_lon'] ?? null) !== null) {
            $lat = (float)$r['exif_lat'];
            $lon = (float)$r['exif_lon'];
        } else {
            $lat = $lon = null;
        }
        return ['taken' => $taken, 'dateSource' => $source, 'lat' => $lat, 'lon' => $lon];
    }

    /**
     * Location of every photo and video in the timeline that has one: [[fileId, lat, lon], ...].
     */
    public function mapPoints(string $userId): array {
        $storage = $this->homeStorage($userId);
        $tableVersion = $storage === null ? null : $this->mediaIndex->sync($userId, $storage);
        if ($tableVersion !== null) {
            return $this->memo['tpoints:' . $userId . ':' . $tableVersion] ??= $this->mediaIndex->points($userId);
        }
        $key = 'points:' . $userId . ':' . self::INDEX_FORMAT . ':' . $this->changesVersion($userId) . ':' . $this->editsVersion($userId);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $cached = $this->cache?->get($key);
        if (is_array($cached)) {
            return $this->memo[$key] = $cached;
        }
        $points = $this->buildMapPoints($userId);
        $this->cache?->set($key, $points, 86400);
        return $this->memo[$key] = $points;
    }

    private function buildMapPoints(string $userId): array {
        $entries = $this->viewEntries($userId, 'timeline');
        $want = array_flip(array_map(static fn ($e) => $e[self::IDX], $entries));
        $storage = $this->homeStorage($userId);
        if ($storage === null) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'h.exif_lat', 'h.exif_lon')
            ->selectAlias('e.lat', 'e_lat')->selectAlias('e.lon', 'e_lon')->selectAlias('e.no_location', 'no_location')
            ->from(HashService::TABLE, 'h')
            ->leftJoin('h', self::EDITS, 'e', $qb->expr()->eq('e.fileid', 'h.fileid'))
            ->where($qb->expr()->eq('h.user_id', $qb->createNamedParameter($userId)));
        $points = [];
        $seen = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $id = (int)$r['fileid'];
            if (!isset($want[$id])) {
                continue;
            }
            $m = self::effective($r + ['mtime' => 0]);
            if ($m['lat'] !== null) {
                $points[] = [$id, round($m['lat'], 5), round($m['lon'], 5)];
            }
            $seen[$id] = true;
        }
        $result->closeCursor();
        // Locations only set by hand on files we haven't read yet.
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid', 'lat', 'lon')->from(self::EDITS)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNotNull('lat'))
            ->andWhere($qb->expr()->eq('no_location', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $id = (int)$r['fileid'];
            if (isset($want[$id]) && !isset($seen[$id]) && $r['lon'] !== null) {
                $points[] = [$id, round((float)$r['lat'], 5), round((float)$r['lon'], 5)];
            }
        }
        $result->closeCursor();
        return $points;
    }

    // ------------------------------------------------------------------- map

    /**
     * "minLat,maxLat,minLon,maxLon" -> floats. Longitudes may run past ±180 when the map is
     * scrolled sideways; a span of 360 or more means the whole world.
     * @throws FeedException
     */
    public static function parseBounds(string $bounds): array {
        $b = array_map('trim', explode(',', $bounds));
        if (count($b) !== 4 || array_filter($b, static fn ($v) => !is_numeric($v)) !== []) {
            throw new FeedException('bounds must be minLat,maxLat,minLon,maxLon', Http::STATUS_BAD_REQUEST);
        }
        return array_map('floatval', $b);
    }

    public static function inBounds(array $b, float $lat, float $lon): bool {
        if ($lat < $b[0] || $lat > $b[1]) {
            return false;
        }
        if ($b[3] - $b[2] >= 360) {
            return true;
        }
        // Bring the longitude into the bounds' range (the map can show 190 as -170).
        foreach ([$lon, $lon - 360, $lon + 360] as $l) {
            if ($l >= $b[2] && $l <= $b[3]) {
                return true;
            }
        }
        return false;
    }

    /**
     * Groups of photos for the map: the area is cut into squares of 180 / 2^zoom degrees, and
     * each square with photos becomes one pin with its average position, how many photos it has,
     * and its newest photo as the picture.
     * @return list<array{center: array{float, float}, count: int, preview: array{fileId: int, etag: string}}>
     * @throws FeedException
     */
    public function mapClusters(string $userId, string $bounds, int $zoom): array {
        $b = self::parseBounds($bounds);
        $zoom = max(0, min(22, $zoom));
        $grid = 180.0 / (2 ** $zoom);
        // Newest first, so the first photo seen in a square is its newest.
        $rank = [];
        foreach ($this->viewEntries($userId, 'timeline') as $i => $e) {
            $rank[$e[self::IDX]] = $i;
        }
        $cells = [];
        foreach ($this->mapPoints($userId) as [$id, $lat, $lon]) {
            if (!isset($rank[$id]) || !self::inBounds($b, $lat, $lon)) {
                continue;
            }
            $key = (int)floor($lat / $grid) . ':' . (int)floor($lon / $grid);
            $c = &$cells[$key];
            if ($c === null) {
                $c = ['lat' => 0.0, 'lon' => 0.0, 'n' => 0, 'best' => PHP_INT_MAX, 'id' => $id];
            }
            $c['lat'] += $lat;
            $c['lon'] += $lon;
            $c['n']++;
            if ($rank[$id] < $c['best']) {
                $c['best'] = $rank[$id];
                $c['id'] = $id;
            }
            unset($c);
        }
        $etags = [];
        foreach (array_chunk(array_column($cells, 'id'), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'etag')->from('filecache')
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($qb->executeQuery()->fetchAll() as $r) {
                $etags[(int)$r['fileid']] = (string)$r['etag'];
            }
        }
        $out = [];
        foreach ($cells as $c) {
            $out[] = [
                'center' => [round($c['lat'] / $c['n'], 6), round($c['lon'] / $c['n'], 6)],
                'count' => $c['n'],
                'preview' => ['fileId' => $c['id'], 'etag' => $etags[$c['id']] ?? ''],
            ];
        }
        return $out;
    }

    /** Where the map opens: the newest photo that has a location. */
    public function mapStart(string $userId): ?array {
        $where = [];
        foreach ($this->mapPoints($userId) as [$id, $lat, $lon]) {
            $where[$id] = [$lat, $lon];
        }
        foreach ($this->viewEntries($userId, 'timeline') as $e) {
            if (isset($where[$e[self::IDX]])) {
                return ['lat' => $where[$e[self::IDX]][0], 'lon' => $where[$e[self::IDX]][1], 'count' => count($where)];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------- folders

    /**
     * Sub-folders of a folder in the user's own files (shares, group folders and external
     * storage are left out), and the folder's id for the folder:<id> view.
     * @throws FeedException
     */
    public function folder(string $userId, string $path): array {
        if (!FeedService::validRoot($path)) {
            throw new FeedException('Bad path', Http::STATUS_BAD_REQUEST);
        }
        $home = $this->homeStorage($userId);
        $userFolder = $this->rootFolder->getUserFolder($userId);
        try {
            $node = $path === '' ? $userFolder : $userFolder->get($path);
        } catch (NotFoundException $e) {
            throw new FeedException('Folder not found', Http::STATUS_NOT_FOUND);
        }
        if (!($node instanceof Folder) || (int)$node->getStorage()->getCache()->getNumericStorageId() !== $home) {
            throw new FeedException('Folder not found', Http::STATUS_NOT_FOUND);
        }
        // Per parent folder: how many photos, and its newest photo (and newest video, if no photo).
        $perParent = [];
        foreach ($this->index($userId) as $e) {
            $p = $e[self::PARENT];
            if (!isset($perParent[$p])) {
                $perParent[$p] = ['n' => 0, 'photo' => null, 'any' => [$e[self::TS], $e[self::IDX]]];
            }
            $perParent[$p]['n']++;
            if ($perParent[$p]['photo'] === null && ($e[self::FLAGS] & self::F_VIDEO) === 0) {
                $perParent[$p]['photo'] = [$e[self::TS], $e[self::IDX]];
            }
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.name', 'f.path')
            ->from('filecache', 'f')
            ->where($qb->expr()->eq('f.parent', $qb->createNamedParameter($node->getId(), IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('f.storage', $qb->createNamedParameter($home, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('f.mimetype', $qb->createNamedParameter($this->dirMime(), IQueryBuilder::PARAM_INT)));
        $subs = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $subs[] = $r;
        }
        $result->closeCursor();
        $folders = [];
        foreach ($subs as $r) {
            $internal = (string)$r['path'];
            $n = 0;
            $photo = $any = null;
            foreach ($this->dirsUnder($home, $internal) as $dir) {
                if (!isset($perParent[$dir])) {
                    continue;
                }
                $pp = $perParent[$dir];
                $n += $pp['n'];
                if ($pp['photo'] !== null && ($photo === null || $pp['photo'] > $photo)) {
                    $photo = $pp['photo'];
                }
                if ($any === null || $pp['any'] > $any) {
                    $any = $pp['any'];
                }
            }
            if ($n === 0) {
                continue;
            }
            $folders[] = [
                'fileId' => (int)$r['fileid'],
                'name' => (string)$r['name'],
                'path' => ChangeLogService::relativePath($internal),
                'count' => $n,
                'cover' => ($photo ?? $any)[1],
            ];
        }
        usort($folders, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return [
            'path' => $path,
            'fileId' => $node->getId(),
            'name' => $path === '' ? '' : $node->getName(),
            'count' => $perParent[$node->getId()]['n'] ?? 0,
            'folders' => $folders,
        ];
    }

    /** File ids of a folder and every folder under it (by internal path). */
    private function dirsUnder(int $storage, string $internal): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid')->from('filecache')
            ->where($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->eq('path_hash', $qb->createNamedParameter(md5($internal))),
                $qb->expr()->like('path', $qb->createNamedParameter($this->db->escapeLikeParameter($internal) . '/%')),
            ))
            ->andWhere($qb->expr()->eq('mimetype', $qb->createNamedParameter($this->dirMime(), IQueryBuilder::PARAM_INT)));
        $out = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $out[] = (int)$id;
        }
        $result->closeCursor();
        return $out;
    }

    private ?int $dirMimeId = null;

    private function dirMime(): int {
        if ($this->dirMimeId === null) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')->from('mimetypes')->where($qb->expr()->eq('mimetype', $qb->createNamedParameter('httpd/unix-directory')));
            $this->dirMimeId = (int)$qb->executeQuery()->fetchOne();
        }
        return $this->dirMimeId;
    }

    // ------------------------------------------------------------------- edits

    /**
     * The user's own files among $ids (the only ones they may edit, archive or add to albums).
     * @return int[]
     */
    /** File sizes: [fileId => bytes]. */
    public function sizes(array $ids): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'size')->from('filecache')
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($r = $result->fetch()) !== false) {
                $out[(int)$r['fileid']] = (int)$r['size'];
            }
            $result->closeCursor();
        }
        return $out;
    }

    public function ownFiles(string $userId, array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > self::EDIT_MAX) {
            throw new FeedException('At most ' . self::EDIT_MAX . ' files at once', Http::STATUS_BAD_REQUEST);
        }
        $own = [];
        foreach ($this->detailRows($ids) as $id => $r) {
            if ($r['owner'] === $userId) {
                $own[] = $id;
            }
        }
        return $own;
    }

    /**
     * Change the date and/or location of the user's own files.
     *   taken: set this date (epoch seconds) on all of them
     *   shift: move each one's date by this many seconds
     *   lat/lon: set this location; noLocation: remove the location
     *   resetDate / resetLocation: back to what the file says
     * @return int how many files were changed
     */
    public function edit(string $userId, array $ids, array $change): int {
        $own = $this->ownFiles($userId, $ids);
        if ($own === []) {
            return 0;
        }
        $rows = $this->detailRows($own);
        $now = $this->now();
        $this->db->beginTransaction();
        try {
            foreach ($own as $id) {
                $r = $rows[$id];
                $cur = [
                    'taken' => $r['e_taken'] === null ? null : (int)$r['e_taken'],
                    'lat' => $r['e_lat'] === null ? null : (float)$r['e_lat'],
                    'lon' => $r['e_lon'] === null ? null : (float)$r['e_lon'],
                    'no_location' => (int)($r['no_location'] ?? 0),
                    'archived' => (int)($r['archived'] ?? 0),
                ];
                if (isset($change['taken'])) {
                    $cur['taken'] = (int)$change['taken'];
                } elseif (isset($change['shift'])) {
                    $cur['taken'] = self::effective($r)['taken'] + (int)$change['shift'];
                } elseif (!empty($change['resetDate'])) {
                    $cur['taken'] = null;
                }
                if (isset($change['lat'], $change['lon'])) {
                    $cur['lat'] = (float)$change['lat'];
                    $cur['lon'] = (float)$change['lon'];
                    $cur['no_location'] = 0;
                } elseif (!empty($change['noLocation'])) {
                    $cur['lat'] = $cur['lon'] = null;
                    $cur['no_location'] = 1;
                } elseif (!empty($change['resetLocation'])) {
                    $cur['lat'] = $cur['lon'] = null;
                    $cur['no_location'] = 0;
                }
                if (array_key_exists('archived', $change)) {
                    $cur['archived'] = $change['archived'] ? 1 : 0;
                }
                $this->saveEdit($id, $userId, $cur, $now, $r['e_fileid'] !== null);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        // Phones see the new date / location / archive state through the media feed.
        $this->changes->logCurrent($own);
        $this->memoChanges = [];
        $this->mediaIndex->forget($userId);
        return count($own);
    }

    private function saveEdit(int $id, string $userId, array $cur, int $now, bool $exists): void {
        $empty = $cur['taken'] === null && $cur['lat'] === null && $cur['no_location'] === 0 && $cur['archived'] === 0;
        if ($empty) {
            if ($exists) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete(self::EDITS)->where($qb->expr()->eq('fileid', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
            }
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $values = [
            'user_id' => $qb->createNamedParameter($userId),
            'taken' => $qb->createNamedParameter($cur['taken'], $cur['taken'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
            'lat' => $qb->createNamedParameter($cur['lat'], $cur['lat'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
            'lon' => $qb->createNamedParameter($cur['lon'], $cur['lon'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
            'no_location' => $qb->createNamedParameter($cur['no_location'], IQueryBuilder::PARAM_INT),
            'archived' => $qb->createNamedParameter($cur['archived'], IQueryBuilder::PARAM_INT),
            'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ];
        if ($exists) {
            $qb->update(self::EDITS);
            foreach ($values as $k => $v) {
                $qb->set($k, $v);
            }
            $qb->where($qb->expr()->eq('fileid', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        } else {
            $values['fileid'] = $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT);
            $qb->insert(self::EDITS)->values($values)->executeStatement();
        }
    }

    /** Milliseconds, so two edits in the same second still change the index version. */
    private function now(): int {
        return (int)floor(microtime(true) * 1000);
    }

    /**
     * Edits (date, location, archived) for the feed, keyed by file id.
     * @return array<int, array>
     */
    public function editsFor(array $ids): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from(self::EDITS)
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($r = $result->fetch()) !== false) {
                $out[(int)$r['fileid']] = $r;
            }
            $result->closeCursor();
        }
        return $out;
    }

    /** Edits of files that no longer exist, and of deleted users. */
    public function cleanup(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('e.fileid')->from(self::EDITS, 'e')
            ->leftJoin('e', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'e.fileid'))
            ->where($qb->expr()->isNull('f.fileid'))
            ->setMaxResults(10000);
        $gone = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $gone[] = (int)$id;
        }
        $result->closeCursor();
        foreach (array_chunk($gone, 1000) as $chunk) {
            $del = $this->db->getQueryBuilder();
            $del->delete(self::EDITS)->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
        }
        return count($gone);
    }

    public function deleteUser(string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::EDITS)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
        $this->mediaIndex->forgetUser($userId);
    }

    /** The owner's File for a file id (null if gone or not a photo/video). */
    public function ownerFile(string $owner, int $fileId): ?File {
        try {
            $node = $this->rootFolder->getUserFolder($owner)->getFirstNodeById($fileId);
        } catch (\Throwable $e) {
            return null;
        }
        return $node instanceof File && self::showable($node->getMimetype()) ? $node : null;
    }
}
