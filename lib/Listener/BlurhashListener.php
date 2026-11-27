<?php

declare(strict_types=1);

namespace OCA\NextSync\Listener;

use OCA\NextSync\Service\BlurhashService;
use OCA\NextSync\Service\HashService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\FilesMetadata\AMetadataEvent;
use Psr\Log\LoggerInterface;

/**
 * Runs after Nextcloud's own blurhash listener (lower priority) on the metadata events, and
 * notices when it has set a new blurhash for one of a user's photos.
 * @template-implements IEventListener<AMetadataEvent>
 */
class BlurhashListener implements IEventListener {
    /** Nextcloud's listener runs at the default priority 0; Symfony runs lower numbers later. */
    public const PRIORITY = -100;

    public function __construct(
        private BlurhashService $blurhash,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!($event instanceof AMetadataEvent)) {
            return;
        }
        try {
            $node = $event->getNode();
            $metadata = $event->getMetadata();
            if (!$metadata->hasKey(BlurhashService::KEY) || !HashService::isUserMedia($node)) {
                return;
            }
            $this->blurhash->seen((int)$node->getId(), $metadata->getString(BlurhashService::KEY));
        } catch (\Throwable $e) {
            $this->logger->warning('NextSync: blurhash listener: ' . $e->getMessage(), ['app' => 'nextsync']);
        }
    }
}
