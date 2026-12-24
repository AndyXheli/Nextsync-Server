<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\AlbumAccess;
use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\MapTilesService;
use OCA\NextSync\Service\PeopleService;
use OCA\NextSync\Service\VideoTranscodeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

/** The NextSync web app (navigation entry), and the page behind a public album link. */
class PageController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $userSession,
        private LibraryService $library,
        private AlbumAccess $albums,
        private PeopleService $people,
        private VideoTranscodeService $videos,
        private MapTilesService $tiles,
        private IL10N $l,
        private IAppManager $appManager,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        $user = $this->userSession->getUser();
        $uid = $user?->getUID() ?? '';
        $response = new TemplateResponse('nextsync', 'main', ['config' => [
            'mode' => 'user',
            'user' => $uid,
            'displayName' => $user?->getDisplayName() ?? '',
            'tz' => $this->library->userZone($uid),
            'people' => $this->people->available(),
            'transcode' => $this->videos->available(),
            'photosAlbums' => $this->albums->photosAvailable(),
            'mapTiles' => array_diff_key($this->tiles->get(), ['host' => 1]),
            'addressSearch' => $this->tiles->addressSearch(),
            'version' => $this->appManager->getAppVersion('nextsync'),
        ]]);
        return $this->prepare($response);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'nextsync_album_link')]
    public function publicAlbum(string $token): TemplateResponse {
        $album = $this->albums->byToken($token);
        if ($album === null) {
            $r = new TemplateResponse('core', '404', [], TemplateResponse::RENDER_AS_GUEST);
            $r->setStatus(Http::STATUS_NOT_FOUND);
            $r->throttle(['action' => 'nextsync_album_link']);
            return $r;
        }
        $response = new PublicTemplateResponse('nextsync', 'main', ['config' => [
            'mode' => 'public',
            'token' => $token,
            'album' => $this->albums->summary($album, null, true),
        ]]);
        $response->setHeaderTitle((string)$album['row']['name']);
        $response->setHeaderDetails($this->l->t('Shared album'));
        return $this->prepare($response);
    }

    private function prepare(TemplateResponse $response): TemplateResponse {
        Util::addStyle('nextsync', 'app');
        // Land outlines for the map (drawn on the page; no map service is used).
        Util::addScript('nextsync', 'world');
        Util::addScript('nextsync', 'phone-apps');
        Util::addScript('nextsync', 'app');
        $csp = new ContentSecurityPolicy();
        // Video streams play through Media Source Extensions (blob: URLs).
        $csp->addAllowedMediaDomain('blob:');
        $csp->addAllowedWorkerSrcDomain('blob:');
        // Map pictures, when a map server is chosen on the admin page (not with the outline map).
        $host = $this->tiles->get()['host'];
        if ($host !== null) {
            $csp->addAllowedImageDomain($host);
        }
        // Address search in Change place (only when the admin allows it).
        if ($this->tiles->addressSearch()) {
            $csp->addAllowedConnectDomain(MapTilesService::SEARCH_HOST);
        }
        $response->setContentSecurityPolicy($csp);
        return $response;
    }
}
