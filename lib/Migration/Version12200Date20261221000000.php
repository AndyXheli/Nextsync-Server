<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.22.0: smart albums. A rule (which places) per album, and the photos the server has already put
 * in it, so a photo the user takes out of the album isn't put back.
 */
class Version12200Date20261221000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('nextsync_smart_albums')) {
            $t = $schema->createTable('nextsync_smart_albums');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            // 'photos' (a Photos app album) or 'nextsync' (NextSync's own, servers without Photos)
            $t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('album_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            // JSON: {"places":[{"town":"Chicago","country":"US"},{"town":null,"country":"AL"}]}
            $t->addColumn('rules', Types::TEXT, ['notnull' => true]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('filled_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['user_id'], 'nextsync_smart_user');
        }
        if (!$schema->hasTable('nextsync_smart_added')) {
            $t = $schema->createTable('nextsync_smart_added');
            $t->addColumn('smart_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->setPrimaryKey(['smart_id', 'fileid']);
        }
        return $schema;
    }
}
