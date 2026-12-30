<?php

declare(strict_types=1);

namespace OCA\NextSync\AppInfo;

use OCA\NextSync\Capabilities;
use OCA\NextSync\Listener\BlurhashListener;
use OCA\NextSync\Listener\FavoriteListener;
use OCA\NextSync\Listener\FileChangedListener;
use OCA\NextSync\Listener\UserDeletedListener;
use OCP\AppFramework\App;
use OCP\FilesMetadata\Event\MetadataBackgroundEvent;
use OCP\FilesMetadata\Event\MetadataLiveEvent;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Events\NodeAddedToFavorite;
use OCP\Files\Events\NodeRemovedFromFavorite;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
    public const APP_ID = 'nextsync';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerEventListener(NodeWrittenEvent::class, FileChangedListener::class);
        $context->registerEventListener(NodeCopiedEvent::class, FileChangedListener::class);
        $context->registerEventListener(NodeDeletedEvent::class, FileChangedListener::class);
        $context->registerEventListener(BeforeNodeDeletedEvent::class, FileChangedListener::class);
        $context->registerEventListener(BeforeNodeRenamedEvent::class, FileChangedListener::class);
        $context->registerEventListener(NodeRenamedEvent::class, FileChangedListener::class);
        // Restoring from the trash fires its own event, not a rename (string: trashbin may be disabled).
        $context->registerEventListener('OCA\\Files_Trashbin\\Events\\NodeRestoredEvent', FileChangedListener::class);
        // Nextcloud's blurhash for a photo appears or changes: send the item through the feed again.
        $context->registerEventListener(MetadataLiveEvent::class, BlurhashListener::class, BlurhashListener::PRIORITY);
        $context->registerEventListener(MetadataBackgroundEvent::class, BlurhashListener::class, BlurhashListener::PRIORITY);
        $context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
        $context->registerEventListener(NodeAddedToFavorite::class, FavoriteListener::class);
        $context->registerEventListener(NodeRemovedFromFavorite::class, FavoriteListener::class);
        $context->registerCapability(Capabilities::class);
        $context->registerSetupCheck(\OCA\NextSync\SetupCheck\PlaceListAge::class);
    }

    public function boot(IBootContext $context): void {
    }
}
