<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Change log for the media feed: one row per add/change/move/delete of a photo or video,
 * per owning user. Rows older than the retention period are pruned daily.
 */
class Version1500Date20261124000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('nextsync_changes')) {
            return null;
        }
        $table = $schema->createTable('nextsync_changes');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
        $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
        $table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        // 1 = added/changed/moved (current state is read at feed time), 2 = deleted (tombstone)
        $table->addColumn('type', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
        // Path relative to the user's files root at the time of the change.
        $table->addColumn('path', Types::TEXT, ['notnull' => false]);
        // For moves: where it was before.
        $table->addColumn('old_path', Types::TEXT, ['notnull' => false]);
        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['user_id', 'id'], 'nextsync_chg_user_id');
        $table->addIndex(['created_at'], 'nextsync_chg_created');
        $table->addIndex(['fileid'], 'nextsync_chg_fileid');
        return $schema;
    }
}
