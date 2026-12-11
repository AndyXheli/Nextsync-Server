<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\AlbumService;
use OCA\NextSync\Service\FeedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/** Albums API under /ocs/v2.php/apps/nextsync/api/v1/albums. See docs/API.md, "Albums". */
class AlbumController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private AlbumService $albums,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function index(): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->listFor($uid));
    }

    #[NoAdminRequired]
    public function create(string $name = '', array $fileIds = []): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->create($uid, $name, $fileIds));
    }

    #[NoAdminRequired]
    public function show(int $id): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->summary($this->albums->readable($uid, $id), $uid));
    }

    #[NoAdminRequired]
    public function update(int $id, ?string $name = null, ?int $cover = null): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->update($uid, $id, $name, $cover));
    }

    /** Deletes your album, or leaves an album shared with you. */
    #[NoAdminRequired]
    public function destroy(int $id): DataResponse {
        return $this->run(function (string $uid) use ($id) {
            $album = $this->albums->readable($uid, $id);
            if ($album['user_id'] === $uid) {
                $this->albums->delete($uid, $id);
            } else {
                $this->albums->leave($uid, $id);
            }
            return ['id' => $id];
        });
    }

    #[NoAdminRequired]
    public function addFiles(int $id, array $fileIds = []): DataResponse {
        return $this->run(function (string $uid) use ($id, $fileIds) {
            $added = $this->albums->addFiles($uid, $id, $fileIds);
            return ['added' => $added, 'album' => $this->albums->summary($this->albums->owned($uid, $id), $uid)];
        });
    }

    #[NoAdminRequired]
    public function removeFiles(int $id, array $fileIds = []): DataResponse {
        return $this->run(function (string $uid) use ($id, $fileIds) {
            $removed = $this->albums->removeFiles($uid, $id, $fileIds);
            return ['removed' => $removed, 'album' => $this->albums->summary($this->albums->owned($uid, $id), $uid)];
        });
    }

    #[NoAdminRequired]
    public function setShares(int $id, array $users = []): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->setShares($uid, $id, $users));
    }

    #[NoAdminRequired]
    public function createLink(int $id): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->createLink($uid, $id));
    }

    #[NoAdminRequired]
    public function deleteLink(int $id): DataResponse {
        return $this->run(fn (string $uid) => $this->albums->deleteLink($uid, $id));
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
