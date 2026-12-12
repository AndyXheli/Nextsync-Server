<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.19.0: the web app's own data.
 *  - nextsync_edits: dates and locations a user corrected, and photos they archived. Kept apart
 *    from nextsync_hash (which is rebuilt whenever a file is re-read) and never written into the
 *    files themselves.
 *  - nextsync_albums, nextsync_album_files, nextsync_album_shares: albums, the photos in them,
 *    and who they are shared with. Public links are a token on the album.
 */
class Version11900Date20261212000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('nextsync_edits')) {
            $t = $schema->createTable('nextsync_edits');
            $t->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('taken', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('lat', Types::FLOAT, ['notnull' => false]);
            $t->addColumn('lon', Types::FLOAT, ['notnull' => false]);
            // 1 = the user removed the location (lat/lon then unused)
            $t->addColumn('no_location', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('archived', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['fileid']);
            $t->addIndex(['user_id', 'updated_at'], 'nextsync_edits_user');
        }

        if (!$schema->hasTable('nextsync_albums')) {
            $t = $schema->createTable('nextsync_albums');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('cover', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('link_token', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['user_id'], 'nextsync_album_user');
            $t->addUniqueIndex(['link_token'], 'nextsync_album_token');
        }

        if (!$schema->hasTable('nextsync_album_files')) {
            $t = $schema->createTable('nextsync_album_files');
            $t->addColumn('album_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('added_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['album_id', 'fileid']);
            $t->addIndex(['fileid'], 'nextsync_albf_file');
        }

        if (!$schema->hasTable('nextsync_album_shares')) {
            $t = $schema->createTable('nextsync_album_shares');
            $t->addColumn('album_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['album_id', 'user_id']);
            $t->addIndex(['user_id'], 'nextsync_albs_user');
        }

        return $schema;
    }
}
