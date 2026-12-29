<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\FeedException;
use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\MemoriesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Memories for the web app and the phones, under /ocs/v2.php/apps/nextsync/api/v1/memories.
 * tz: the viewer's time zone (IANA name); empty = the user's Nextcloud time zone. See docs/API.md.
 */
class MemoriesController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private MemoriesService $memories,
        private LibraryService $library,
        private IUserSession $userSession,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /** GET memories?tz= : {tz, memories: [...]} the memories to show now. */
    #[NoAdminRequired]
    public function current(string $tz = ''): DataResponse {
        return $this->run(function (string $uid) use ($tz) {
            $tz = $tz === '' ? $this->library->userZone($uid) : $tz;
            return ['tz' => $tz, 'memories' => $this->memories->current($uid, $tz)];
        });
    }

    /** GET memories/page?tz= : {shelves: [{id, count, cards}]} the whole Memories page. */
    #[NoAdminRequired]
    public function page(string $tz = ''): DataResponse {
        return $this->run(fn (string $uid) => ['shelves' => $this->memories->page($uid, $tz === '' ? $this->library->userZone($uid) : $tz)]);
    }

    /** GET memories/years?tz= : {years: [{year, towns, countries, photos, cover}]} newest first. */
    #[NoAdminRequired]
    public function years(string $tz = ''): DataResponse {
        return $this->run(fn (string $uid) => ['years' => $this->memories->years($uid, $tz === '' ? $this->library->userZone($uid) : $tz)]);
    }

    /** GET memories/trips?tz= : {trips: [trip cards]} every trip, newest first. */
    #[NoAdminRequired]
    public function trips(string $tz = ''): DataResponse {
        return $this->run(fn (string $uid) => ['trips' => $this->memories->trips($uid, $tz === '' ? $this->library->userZone($uid) : $tz)]);
    }

    /** GET memories/trip/{start}?tz= : one trip with its days. */
    #[NoAdminRequired]
    public function trip(string $start, string $tz = ''): DataResponse {
        return $this->run(fn (string $uid) => $this->memories->trip($uid, $tz === '' ? $this->library->userZone($uid) : $tz, $start));
    }

    /** GET memories/year/{year}?tz= : Year in places. */
    #[NoAdminRequired]
    public function year(int $year, string $tz = ''): DataResponse {
        return $this->run(fn (string $uid) => $this->memories->year($uid, $tz === '' ? $this->library->userZone($uid) : $tz, $year));
    }

    private function run(callable $fn): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            return new DataResponse($fn($user->getUID()));
        } catch (FeedException $e) {
            if ($e->getStatus() >= 500) {
                $this->logger->error('NextSync: ' . $this->request->getPathInfo() . ' failed for ' . $user->getUID() . ': ' . $e->getMessage(), ['exception' => $e]);
            }
            return new DataResponse(['message' => $e->getMessage()], $e->getStatus());
        }
    }
}
