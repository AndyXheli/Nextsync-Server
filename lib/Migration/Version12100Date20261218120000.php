<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.21.0-beta.1: the library table. One row per photo/video in a user's own folder with what the
 * web app needs (date, folder, flags, location, place), kept up to date from the change log, so
 * the library no longer has to be rebuilt from all files after every change. Filled per user by
 * a background job; until a user's rows are ready, the library is built the old way.
 */
class Version12100Date20261218120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('nextsync_media')) {
            $t = $schema->createTable('nextsync_media');
            $t->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('parent', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            // date taken (Unix seconds): edited, else from the file, else modified
            $t->addColumn('taken', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            // LibraryService F_* flags (archived, video, Live Photo, located, edited)
            $t->addColumn('flags', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('lat', Types::FLOAT, ['notnull' => false]);
            $t->addColumn('lon', Types::FLOAT, ['notnull' => false]);
            $t->addColumn('place', Types::STRING, ['notnull' => false, 'length' => 200]);
            $t->addColumn('country', Types::STRING, ['notnull' => false, 'length' => 2]);
            $t->setPrimaryKey(['fileid']);
            $t->addIndex(['user_id', 'taken'], 'nextsync_media_taken');
            $t->addIndex(['user_id', 'parent'], 'nextsync_media_parent');
        }
        if (!$schema->hasTable('nextsync_media_state')) {
            $t = $schema->createTable('nextsync_media_state');
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('storage', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('format', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            // the user's change-log id the rows include
            $t->addColumn('change_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            // highest file id seen, to notice files added without a change (files:scan)
            $t->addColumn('max_fileid', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            // which town list the place names come from
            $t->addColumn('places_built', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('checked_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('built_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['user_id']);
        }
        return $schema;
    }
}
