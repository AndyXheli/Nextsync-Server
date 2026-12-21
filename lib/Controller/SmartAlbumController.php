<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\FeedException;
use OCA\NextSync\Service\SmartAlbumService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Smart albums under /ocs/v2.php/apps/nextsync/api/v1/smart-albums. See docs/API.md, "Smart albums".
 */
class SmartAlbumController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private SmartAlbumService $smart,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function index(): DataResponse {
        return $this->run(fn (string $uid) => ['smartAlbums' => $this->smart->listFor($uid)]);
    }

    /** POST {name, places: [{town?, country}]}: makes the album and fills it. */
    #[NoAdminRequired]
    public function create(string $name = '', array $places = []): DataResponse {
        return $this->run(fn (string $uid) => $this->smart->create($uid, $name, $places));
    }

    /** Stops filling the album (the album and its photos stay). */
    #[NoAdminRequired]
    public function destroy(int $id): DataResponse {
        return $this->run(function (string $uid) use ($id) {
            $this->smart->delete($uid, $id);
            return ['id' => $id];
        });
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
