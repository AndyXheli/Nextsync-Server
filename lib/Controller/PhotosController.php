<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\AlbumAccess;
use OCA\NextSync\Service\AlbumService;
use OCA\NextSync\Service\FeedException;
use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\PeopleService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The web app's photo API (also usable by the phones), all under /ocs/v2.php/apps/nextsync/api/v1/.
 * See docs/API.md, "Library".
 */
class PhotosController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private LibraryService $library,
        private AlbumAccess $albums,
        private PeopleService $people,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    /** GET photos/days?view=&tz=&filter=&from=&to= : [[day, count], ...] newest first. */
    #[NoAdminRequired]
    public function days(string $view = 'timeline', string $tz = '', string $filter = '', int $from = 0, int $to = 0): DataResponse {
        return $this->run(function (string $uid) use ($view, $tz, $filter, $from, $to) {
            $entries = LibraryService::filter($this->entries($uid, $view), $filter, $from, $to);
            $tz = $tz === '' ? $this->library->userZone($uid) : $tz;
            return ['view' => $view, 'tz' => $tz, 'total' => count($entries), 'days' => $this->library->days($entries, $tz)];
        });
    }

    /** GET photos?view=&offset=&limit=&filter=&from=&to= : one page of a view, newest first. */
    #[NoAdminRequired]
    public function list(string $view = 'timeline', int $offset = 0, int $limit = 200, string $filter = '', int $from = 0, int $to = 0): DataResponse {
        return $this->run(fn (string $uid) => $this->library->page(LibraryService::filter($this->entries($uid, $view), $filter, $from, $to), $offset, $limit, $uid));
    }

    /** GET places : [{name, count, cover, lat, lon}] where the user's photos were taken. */
    #[NoAdminRequired]
    public function places(): DataResponse {
        return $this->run(fn (string $uid) => ['places' => $this->library->placesList($uid)]);
    }

    /**
     * GET search?q= : what matches, for the search box: places, people, tags and albums by name,
     * and how many photos match by file or folder name (view=search:<q> lists them all).
     */
    #[NoAdminRequired]
    public function search(string $q = ''): DataResponse {
        return $this->run(function (string $uid) use ($q) {
            $q = trim($q);
            if (mb_strlen($q) < 2) {
                return ['q' => $q, 'places' => [], 'people' => [], 'tags' => [], 'albums' => [], 'count' => 0];
            }
            $n = mb_strtolower($q);
            $has = static fn (string $name) => str_contains(mb_strtolower($name), $n);
            $albums = $this->albums->listFor($uid);
            return [
                'q' => $q,
                'places' => array_slice(array_values(array_filter($this->library->placesList($uid), fn ($p) => $has($p['name']))), 0, 8),
                'people' => array_slice(array_values(array_filter($this->people->people($uid), fn ($p) => $p['name'] !== '' && $has($p['name']))), 0, 8),
                'tags' => array_slice(array_values(array_filter($this->people->tags($uid), fn ($t) => $has($t['name']))), 0, 8),
                'albums' => array_slice(array_values(array_filter(array_merge($albums['own'], $albums['shared']), fn ($a) => $has($a['name']))), 0, 8),
                'count' => count($this->entries($uid, 'search:' . $q)),
            ];
        });
    }

    /** GET photos/items?ids=1,2,3 : details of the user's own photos. */
    #[NoAdminRequired]
    public function items(string $ids = ''): DataResponse {
        return $this->run(function (string $uid) use ($ids) {
            $list = array_values(array_filter(array_map('intval', explode(',', $ids)), static fn ($i) => $i > 0));
            if (count($list) > LibraryService::ITEMS_MAX) {
                throw new FeedException('At most ' . LibraryService::ITEMS_MAX . ' ids', Http::STATUS_BAD_REQUEST);
            }
            $own = array_flip($this->library->ownFiles($uid, $list));
            $items = $this->library->items(array_values(array_filter($list, static fn ($i) => isset($own[$i]))), $uid);
            foreach ($items as &$item) {
                $item['people'] = $this->people->facesIn($uid, $item['fileId']);
            }
            return ['items' => $items];
        });
    }

    /**
     * POST photos/edit {fileIds, taken?|shift?|resetDate?, lat?+lon?|noLocation?|resetLocation?}
     * Changes are kept by NextSync; the files themselves aren't rewritten.
     */
    #[NoAdminRequired]
    public function edit(array $fileIds = [], ?int $taken = null, ?int $shift = null, bool $resetDate = false,
        ?float $lat = null, ?float $lon = null, bool $noLocation = false, bool $resetLocation = false): DataResponse {
        return $this->run(function (string $uid) use ($fileIds, $taken, $shift, $resetDate, $lat, $lon, $noLocation, $resetLocation) {
            if (($lat === null) !== ($lon === null) || ($lat !== null && (abs($lat) > 90 || abs($lon) > 180))) {
                throw new FeedException('lat and lon go together: lat -90..90, lon -180..180', Http::STATUS_BAD_REQUEST);
            }
            $change = array_filter([
                'taken' => $taken, 'shift' => $shift, 'resetDate' => $resetDate ?: null,
                'lat' => $lat, 'lon' => $lon, 'noLocation' => $noLocation ?: null, 'resetLocation' => $resetLocation ?: null,
            ], static fn ($v) => $v !== null);
            if ($change === []) {
                throw new FeedException('Nothing to change', Http::STATUS_BAD_REQUEST);
            }
            return ['changed' => $this->library->edit($uid, $fileIds, $change)];
        });
    }

    /** POST photos/archive {fileIds, archived} : hide from (or bring back to) the timeline. */
    #[NoAdminRequired]
    public function archive(array $fileIds = [], bool $archived = true): DataResponse {
        return $this->run(fn (string $uid) => ['changed' => $this->library->edit($uid, $fileIds, ['archived' => $archived])]);
    }

    /** GET map : [[fileId, lat, lon], ...] for every photo in the timeline with a location. */
    #[NoAdminRequired]
    public function map(): DataResponse {
        return $this->run(fn (string $uid) => ['points' => $this->library->mapPoints($uid)]);
    }

    /** GET map/clusters?bounds=minLat,maxLat,minLon,maxLon&zoom= : photo pins for the map. */
    #[NoAdminRequired]
    public function mapClusters(string $bounds = '', int $zoom = 2): DataResponse {
        return $this->run(fn (string $uid) => ['clusters' => $this->library->mapClusters($uid, $bounds, $zoom)]);
    }

    /** GET map/start : where the map opens (the newest photo with a location). */
    #[NoAdminRequired]
    public function mapStart(): DataResponse {
        return $this->run(fn (string $uid) => ['start' => $this->library->mapStart($uid)]);
    }

    /** GET folders?path= : sub-folders with photos in them; photos of the folder via view=folder:<fileId>. */
    #[NoAdminRequired]
    public function folders(string $path = ''): DataResponse {
        return $this->run(fn (string $uid) => $this->library->folder($uid, trim($path, '/')));
    }

    /** GET people : the user's people from Recognize. */
    #[NoAdminRequired]
    public function people(): DataResponse {
        return $this->run(fn (string $uid) => ['available' => $this->people->available(), 'people' => $this->people->people($uid)]);
    }

    /** PUT people/{id} {name} */
    #[NoAdminRequired]
    public function renamePerson(int $id, string $name = ''): DataResponse {
        return $this->run(function (string $uid) use ($id, $name) {
            $this->people->rename($uid, $id, $name);
            return ['id' => $id, 'name' => trim($name)];
        });
    }

    /** GET people/{id}/faces : every face of this person, biggest first. */
    #[NoAdminRequired]
    public function personFaces(int $id): DataResponse {
        return $this->run(fn (string $uid) => ['faces' => $this->people->faces($uid, $id)]);
    }

    /** PUT people/{id}/cover {detectionId} : the face shown for this person. */
    #[NoAdminRequired]
    public function personCover(int $id, int $detectionId = 0): DataResponse {
        return $this->run(function (string $uid) use ($id, $detectionId) {
            $this->people->setCover($uid, $id, $detectionId);
            return ['id' => $id, 'detectionId' => $detectionId];
        });
    }

    /** POST people/{id}/merge {people: [ids]} : move their faces into this person. */
    #[NoAdminRequired]
    public function personMerge(int $id, array $people = []): DataResponse {
        return $this->run(fn (string $uid) => ['moved' => $this->people->merge($uid, $id, $people)]);
    }

    /** POST people/{id}/remove {fileIds} : "not this person" for these photos. */
    #[NoAdminRequired]
    public function personRemove(int $id, array $fileIds = []): DataResponse {
        return $this->run(fn (string $uid) => ['removed' => $this->people->removeFaces($uid, $id, $fileIds)]);
    }

    /** GET tags : visible tags on the user's photos. */
    #[NoAdminRequired]
    public function tags(): DataResponse {
        return $this->run(fn (string $uid) => ['tags' => $this->people->tags($uid)]);
    }

    /** Entries of a view for the signed-in user. @throws FeedException */
    private function entries(string $uid, string $view): array {
        [$kind, $arg] = array_pad(explode(':', $view, 2), 2, '');
        if (in_array($kind, ['person', 'tag'], true) && !ctype_digit($arg)) {
            throw new FeedException('Bad view', Http::STATUS_BAD_REQUEST);
        }
        return match ($kind) {
            'album' => $this->albums->entries($this->albums->readable($uid, $arg)),
            'place' => LibraryService::onlyIds($this->library->viewEntries($uid, 'timeline'), $this->library->placeFiles($uid, $arg)),
            'search' => $this->searchEntries($uid, $arg),
            'person' => LibraryService::onlyIds($this->library->index($uid), $this->people->personFiles($uid, (int)$arg)),
            'tag' => LibraryService::onlyIds($this->library->viewEntries($uid, 'timeline'), $this->people->tagFiles((int)$arg)),
            default => $this->library->viewEntries($uid, $view),
        };
    }

    /** Photos matching by file/folder name or place, plus those of matching people, tags and albums. */
    private function searchEntries(string $uid, string $q): array {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $n = mb_strtolower($q);
        $ids = array_flip($this->library->searchFiles($uid, $q));
        foreach ($this->people->people($uid) as $p) {
            if ($p['name'] !== '' && str_contains(mb_strtolower($p['name']), $n)) {
                $ids += array_flip($this->people->personFiles($uid, $p['id']));
            }
        }
        foreach ($this->people->tags($uid) as $t) {
            if (str_contains(mb_strtolower($t['name']), $n)) {
                $ids += array_flip($this->people->tagFiles($t['id']));
            }
        }
        $own = $this->library->index($uid);
        $albums = $this->albums->listFor($uid);
        foreach ($albums['own'] as $a) {
            if (str_contains(mb_strtolower($a['name']), $n)) {
                foreach ($this->albums->entries($this->albums->readable($uid, (string)$a['id'])) as $e) {
                    $ids[$e[0]] = true;
                }
            }
        }
        return LibraryService::onlyIds($own, array_keys($ids));
    }

    private function run(callable $fn): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            return new DataResponse($fn($user->getUID()));
        } catch (FeedException $e) {
            return new DataResponse(['message' => $e->getMessage()], $e->getStatus());
        }
    }
}
