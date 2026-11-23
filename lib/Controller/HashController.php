<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\HashService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

class HashController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private HashService $hashes,
        private IUserSession $userSession,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * GET /ocs/v2.php/apps/nextsync/api/v1/status
     */
    #[NoAdminRequired]
    public function status(): DataResponse {
        return new DataResponse([
            'enabled' => true,
            'algorithm' => 'sha1',
            'checkMax' => HashService::CHECK_MAX,
        ]);
    }

    /**
     * POST /ocs/v2.php/apps/nextsync/api/v1/check
     * Body: {"checksums": ["<sha1 hex>", ...]}  (max 5000)
     * Returns: {"found": {"<sha1>": [{"fileId", "path", "size", "mtime"}]}}
     * Only files the signed-in user can see are returned. Hashes not in "found" are not on the server
     * (or not hashed yet - see the "pending" note in the README).
     */
    #[NoAdminRequired]
    public function check(array $checksums = []): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse([], Http::STATUS_UNAUTHORIZED);
        }
        if (count($checksums) > HashService::CHECK_MAX) {
            return new DataResponse(['message' => 'Too many checksums, max ' . HashService::CHECK_MAX], Http::STATUS_BAD_REQUEST);
        }
        $found = $this->hashes->findForUser($user->getUID(), $checksums);
        return new DataResponse(['found' => (object)$found]);
    }
}
