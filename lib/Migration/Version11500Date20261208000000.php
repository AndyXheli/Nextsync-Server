<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCA\NextSync\Service\LivePhotoTagService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.15.0: the server tags Live Photo pairs in Nextcloud (files metadata "files-live-photo"), so
 * the phones no longer have to. Start a one-time background pass for the pairs already there.
 */
class Version11500Date20261208000000 extends SimpleMigrationStep {
    public function __construct(private IAppConfig $config) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        if (!$this->config->hasKey('nextsync', LivePhotoTagService::BACKFILL_KEY)) {
            $this->config->setValueInt('nextsync', LivePhotoTagService::BACKFILL_KEY, 0);
            $output->info('NextSync: existing Live Photos queued for a one-time tagging pass (background job)');
        }
    }
}
