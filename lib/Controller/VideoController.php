<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\VideoTranscodeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * HLS stream of a smaller copy of the user's own video (see VideoTranscodeService), for the phones:
 *   GET /index.php/apps/nextsync/video/{fileId}/index.m3u8   (starts the copy, waits for the first seconds)
 *   GET /index.php/apps/nextsync/video/{fileId}/s00000.ts    (segments, listed in the playlist)
 * Plain (not OCS) routes so a video player can fetch them with the app password.
 */
class VideoController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private VideoTranscodeService $videos,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function playlist(int $fileId): Response {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
        }
        if (!$this->videos->available()) {
            return new JSONResponse(['message' => 'Transcoding is not available on this server'], Http::STATUS_NOT_IMPLEMENTED);
        }
        $file = $this->videos->userVideo($user->getUID(), $fileId);
        if ($file === null) {
            return new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
        }
        $text = $this->videos->playlist($file);
        if ($text === null) {
            // Busy or failed: the phone plays the original instead.
            return new JSONResponse(['message' => 'Not available right now'], Http::STATUS_SERVICE_UNAVAILABLE);
        }
        $response = new DataDisplayResponse($text, Http::STATUS_OK, ['Content-Type' => 'application/vnd.apple.mpegurl']);
        $response->cacheFor(0);
        return $response;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function segment(int $fileId, string $name): Response {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
        }
        $file = $this->videos->userVideo($user->getUID(), $fileId);
        $path = $file === null ? null : $this->videos->segmentPath($file, $name);
        if ($path === null) {
            return new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
        }
        $response = new DataDisplayResponse((string)file_get_contents($path), Http::STATUS_OK, ['Content-Type' => 'video/mp2t']);
        $response->cacheFor(86400, false, true);
        return $response;
    }
}
