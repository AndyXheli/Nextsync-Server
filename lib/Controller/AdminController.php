<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\DriveAccessService;
use OCA\NextSync\Service\FullCheckService;
use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\MapTilesService;
use OCA\NextSync\Service\PlaceListService;
use OCA\NextSync\Service\SetupService;
use OCA\NextSync\Service\StatsService;
use OCA\NextSync\Service\VideoTranscodeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\ICacheFactory;
use OCP\IRequest;

/**
 * Backend for the admin settings page.
 * No #[NoAdminRequired] on purpose: Nextcloud rejects every call from non-admins,
 * and POSTs also need the page's CSRF token.
 */
class AdminController extends Controller {
    /** Seconds of hashing per "Hash now" request; the page keeps calling until nothing is pending. */
    private const RUN_SECONDS = 20;

    public function __construct(
        string $appName,
        IRequest $request,
        private HashService $hashes,
        private StatsService $stats,
        private FullCheckService $fullCheck,
        private PlaceListService $placeList,
        private ICacheFactory $cacheFactory,
        private SetupService $setup,
        private VideoTranscodeService $videos,
        private MapTilesService $tiles,
        private DriveAccessService $drive,
    ) {
        parent::__construct($appName, $request);
    }

    public function status(): DataResponse {
        return new DataResponse($this->snapshot());
    }

    /**
     * Every account for the user list, with profile, storage and photo statistics. Cached for a
     * minute (with a memory cache configured); ?refresh=1 recomputes.
     */
    public function users(bool $refresh = false): DataResponse {
        $cache = $this->cacheFactory->createDistributed('nextsync-admin');
        $users = $refresh ? null : $cache->get('users');
        if (!is_array($users)) {
            $users = ['users' => $this->stats->users(), 'computedAt' => time()];
            $cache->set('users', $users, 60);
        }
        return new DataResponse($users);
    }

    /** "Web app and server": checks and usage. */
    public function setup(bool $test = false): DataResponse {
        return new DataResponse($this->setup->info($test));
    }

    /** Video conversion settings: on/off, space for the copies, ffmpeg's path ('' = automatic). */
    public function saveVideo(bool $enabled = true, int $cacheGb = 20, string $ffmpeg = ''): DataResponse {
        try {
            $this->videos->setFfmpegPath($ffmpeg);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        $this->videos->configure($enabled, $cacheGb);
        return new DataResponse($this->setup->info());
    }

    /** Map pictures: "osm", "outline" or "custom" with a tile server address. */
    public function saveMap(string $mode = 'osm', string $url = '', string $attribution = '', ?bool $addressSearch = null): DataResponse {
        try {
            $this->tiles->set($mode, $url, $attribution);
            if ($addressSearch !== null) {
                $this->tiles->setAddressSearch($addressSearch);
            }
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new DataResponse($this->setup->info());
    }

    /**
     * Drive tab in the phone apps: "off", "all" or "groups" (with the chosen group ids).
     * @param list<string> $groups
     */
    public function saveDrive(string $mode = 'off', array $groups = []): DataResponse {
        try {
            $this->drive->set($mode, $groups);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new DataResponse($this->setup->info());
    }

    /** Delete the stored video copies (they're made again when played). */
    public function clearVideo(): DataResponse {
        $this->videos->clear();
        return new DataResponse($this->setup->info());
    }

    /** Recompute the (cached) location statistics now. */
    public function refreshLocation(): DataResponse {
        return new DataResponse($this->stats->all(true) + ['placeList' => $this->placeList->info()]);
    }

    /**
     * "Update place list": download the public GeoNames town list and rebuild the local copy.
     * Only that public file is downloaded; nothing is sent, and lookups stay on this server.
     */
    public function updatePlaces(): DataResponse {
        try {
            $this->placeList->update();
        } catch (\RuntimeException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
        }
        // The page then calls "location" to recount place names: that new request picks up the new list.
        return new DataResponse(['placeList' => $this->placeList->info()]);
    }

    /** One batch of work: a running full check first, otherwise new and changed files. */
    public function run(): DataResponse {
        if ($this->fullCheck->state()['active']) {
            $this->fullCheck->runFor(self::RUN_SECONDS, 'admin-full');
            return new DataResponse($this->snapshot());
        }
        $tally = $this->hashes->runFor(self::RUN_SECONDS);
        return new DataResponse($this->snapshot() + ['lastRun' => (object)$tally]);
    }

    /** "Check everything": start a full check (the page then calls run until it's done). */
    public function startFullCheck(): DataResponse {
        $this->fullCheck->start();
        return new DataResponse($this->snapshot());
    }

    public function stopFullCheck(): DataResponse {
        $this->fullCheck->stop();
        return new DataResponse($this->snapshot());
    }

    public function retryFailed(): DataResponse {
        $this->hashes->retryFailed();
        return new DataResponse($this->snapshot());
    }

    private function snapshot(): array {
        return $this->stats->all() + ['placeList' => $this->placeList->info()];
    }
}
