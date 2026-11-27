<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCA\NextSync\Service\BlurhashService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.13.0: media feed items carry Nextcloud's blurhash. Keep the last value sent so a new or
 * changed one is noticed, and start a one-time background pass so existing images that
 * already have one come through the feed as changes.
 */
class Version11300Date20261127000000 extends SimpleMigrationStep {
    public function __construct(private IAppConfig $config) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('blurhash')) {
            return null;
        }
        $table->addColumn('blurhash', Types::STRING, ['notnull' => false, 'length' => 128]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->config->setValueInt('nextsync', BlurhashService::BACKFILL_KEY, 0);
        $output->info('NextSync: existing images queued for a one-time blurhash pass (background job)');
    }
}
