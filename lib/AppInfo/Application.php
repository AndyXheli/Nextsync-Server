<?php

declare(strict_types=1);

namespace OCA\NextSync\AppInfo;

use OCA\NextSync\Capabilities;
use OCA\NextSync\Listener\FileChangedListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;

class Application extends App implements IBootstrap {
    public const APP_ID = 'nextsync';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerEventListener(NodeWrittenEvent::class, FileChangedListener::class);
        $context->registerEventListener(NodeCopiedEvent::class, FileChangedListener::class);
        $context->registerEventListener(NodeDeletedEvent::class, FileChangedListener::class);
        $context->registerCapability(Capabilities::class);
    }

    public function boot(IBootContext $context): void {
    }
}
