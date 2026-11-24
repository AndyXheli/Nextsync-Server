<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\FeedException;
use OCA\NextSync\Service\FeedService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

class FeedController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private FeedService $feed,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * GET /ocs/v2.php/apps/nextsync/api/v1/media?root=<path>&cursor=<cursor>&limit=<n>
     * The signed-in user's own photos and videos under root: snapshot first, then changes.
     */
    #[NoAdminRequired]
    public function media(string $root = '', string $cursor = '', string $limit = ''): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
        }
        if ($limit !== '' && !ctype_digit($limit)) {
            return new DataResponse(['message' => 'limit must be a number'], Http::STATUS_BAD_REQUEST);
        }
        try {
            return new DataResponse($this->feed->page(
                $user->getUID(),
                $root,
                $cursor === '' ? null : $cursor,
                $limit === '' ? FeedService::PAGE_DEFAULT : (int)$limit,
            ));
        } catch (FeedException $e) {
            return new DataResponse(['message' => $e->getMessage()], $e->getStatus());
        }
    }
}
