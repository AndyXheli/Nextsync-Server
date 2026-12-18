<?php

declare(strict_types=1);

namespace OCA\NextSync\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * POST client-error : the web app reports its own errors (script errors in the browser), so they
 * end up in Nextcloud's log next to the server's. At most 20 per user per hour.
 */
class ClientLogController extends OCSController {
    private const PER_HOUR = 20;

    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $userSession,
        private ICacheFactory $cacheFactory,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function report(string $message = '', string $where = '', string $stack = '', string $view = '', string $version = ''): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new DataResponse([], Http::STATUS_UNAUTHORIZED);
        }
        $uid = $user->getUID();
        $cache = $this->cacheFactory->createDistributed('nextsync-clientlog');
        $key = 'n:' . $uid . ':' . intdiv(time(), 3600);
        $n = (int)($cache->get($key) ?? 0);
        if ($n >= self::PER_HOUR) {
            return new DataResponse(['logged' => false]);
        }
        $cache->set($key, $n + 1, 3600);
        $cut = static fn (string $s, int $max) => mb_substr(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', ' ', $s) ?? '', 0, $max);
        $this->logger->warning(sprintf('NextSync web app error for %s on %s (version %s): %s at %s', $uid, $cut($view, 200), $cut($version, 40), $cut($message, 500), $cut($where, 300)), [
            'app' => 'nextsync',
            'stack' => $cut($stack, 4000),
            'userAgent' => $cut((string)$this->request->getHeader('User-Agent'), 300),
        ]);
        return new DataResponse(['logged' => true]);
    }
}
