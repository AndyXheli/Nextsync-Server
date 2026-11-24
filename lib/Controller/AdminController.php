<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\StatsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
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
    ) {
        parent::__construct($appName, $request);
    }

    public function status(): DataResponse {
        return new DataResponse($this->snapshot());
    }

    /** Recompute the (cached) location statistics now. */
    public function refreshLocation(): DataResponse {
        return new DataResponse($this->stats->all(true));
    }

    public function run(): DataResponse {
        $tally = $this->hashes->runFor(self::RUN_SECONDS);
        return new DataResponse($this->snapshot() + ['lastRun' => (object)$tally]);
    }

    public function retryFailed(): DataResponse {
        $this->hashes->retryFailed();
        return new DataResponse($this->snapshot());
    }

    public function reset(): DataResponse {
        $this->hashes->reset();
        return new DataResponse($this->snapshot());
    }

    private function snapshot(): array {
        return $this->stats->all();
    }
}
