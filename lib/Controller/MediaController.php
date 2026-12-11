<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Http\FileRangeResponse;
use OCA\NextSync\Service\AlbumService;
use OCA\NextSync\Service\FeedException;
use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\LivePhotoService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Previews and files of photos in albums that someone shared with you, and in public album
 * links. (Your own photos use Nextcloud's own previews and WebDAV.)
 */
class MediaController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private AlbumService $albums,
        private LibraryService $library,
        private IPreview $preview,
        private LivePhotoService $livePhotos,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    // ------------------------------------------------------------------- own files

    /** GET /file/{fileId}: one of your own photos or videos (with Range, for seeking videos). */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function ownFile(int $fileId, int $download = 0): Response {
        $user = $this->userSession->getUser();
        $file = $user === null ? null : $this->library->ownerFile($user->getUID(), $fileId);
        if ($file === null || $this->library->ownFiles($user->getUID(), [$fileId]) === []) {
            return $this->notFound();
        }
        return new FileRangeResponse($file, $this->request->getHeader('Range') ?: null, $download === 1);
    }

    // ------------------------------------------------------------------- shared albums

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function albumPreview(int $id, int $fileId, int $x = 256, int $y = 256, int $a = 1): Response {
        $album = $this->sharedAlbum($id);
        return $album === null ? $this->notFound() : $this->previewOf($album, $fileId, $x, $y, $a === 1);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function albumFile(int $id, int $fileId, int $download = 0): Response {
        $album = $this->sharedAlbum($id);
        return $album === null ? $this->notFound() : $this->fileOf($album, $fileId, $download === 1);
    }

    private function sharedAlbum(int $id): ?array {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return null;
        }
        try {
            return $this->albums->readable($user->getUID(), $id);
        } catch (FeedException $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------- public links

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'nextsync_album_link')]
    public function publicAlbum(string $token): Response {
        $album = $this->albums->findByToken($token);
        if ($album === null) {
            return $this->throttled();
        }
        return new JSONResponse($this->albums->summary($album, null, true));
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'nextsync_album_link')]
    public function publicDays(string $token, string $tz = 'UTC'): Response {
        $album = $this->albums->findByToken($token);
        if ($album === null) {
            return $this->throttled();
        }
        try {
            $entries = $this->albums->entries($album);
            return new JSONResponse(['total' => count($entries), 'days' => $this->library->days($entries, $tz)]);
        } catch (FeedException $e) {
            return new JSONResponse(['message' => $e->getMessage()], $e->getStatus());
        }
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'nextsync_album_link')]
    public function publicPhotos(string $token, int $offset = 0, int $limit = 200): Response {
        $album = $this->albums->findByToken($token);
        if ($album === null) {
            return $this->throttled();
        }
        try {
            return new JSONResponse($this->library->page($this->albums->entries($album), $offset, $limit, null, true));
        } catch (FeedException $e) {
            return new JSONResponse(['message' => $e->getMessage()], $e->getStatus());
        }
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'nextsync_album_link')]
    public function publicPreview(string $token, int $fileId, int $x = 256, int $y = 256, int $a = 1): Response {
        $album = $this->albums->findByToken($token);
        return $album === null ? $this->throttled() : $this->previewOf($album, $fileId, $x, $y, $a === 1);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'nextsync_album_link')]
    public function publicFile(string $token, int $fileId, int $download = 0): Response {
        $album = $this->albums->findByToken($token);
        return $album === null ? $this->throttled() : $this->fileOf($album, $fileId, $download === 1);
    }

    // ------------------------------------------------------------------- helpers

    private function previewOf(array $album, int $fileId, int $x, int $y, bool $keepAspect): Response {
        $file = $this->albumFileNode($album, $fileId);
        if ($file === null) {
            return $this->notFound();
        }
        $x = max(32, min(4096, $x));
        $y = max(32, min(4096, $y));
        try {
            $p = $this->preview->getPreview($file, $x, $y, !$keepAspect);
        } catch (\Throwable $e) {
            return $this->notFound();
        }
        $response = new FileDisplayResponse($p, Http::STATUS_OK, ['Content-Type' => $p->getMimeType()]);
        $response->cacheFor(7 * 86400, false, true);
        return $response;
    }

    private function fileOf(array $album, int $fileId, bool $download): Response {
        $file = $this->albumFileNode($album, $fileId);
        if ($file === null) {
            return $this->notFound();
        }
        return new FileRangeResponse($file, $this->request->getHeader('Range') ?: null, $download);
    }

    /** The album owner's file, if it is in the album (a Live Photo's video goes with its photo). */
    private function albumFileNode(array $album, int $fileId): ?\OCP\Files\File {
        $owner = (string)$album['user_id'];
        $file = $this->library->ownerFile($owner, $fileId);
        if ($file === null) {
            return null;
        }
        if ($this->albums->contains($album, $fileId)) {
            return $file;
        }
        foreach ($this->livePhotos->partnersOf([$fileId]) as $partner) {
            if ($this->albums->contains($album, (int)$partner)) {
                return $file;
            }
        }
        return null;
    }

    private function notFound(): Response {
        return new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
    }

    private function throttled(): Response {
        $r = new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
        $r->throttle(['action' => 'nextsync_album_link']);
        return $r;
    }
}
