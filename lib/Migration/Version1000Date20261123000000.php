<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261123000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('nextsync_hash')) {
            return null;
        }
        $table = $schema->createTable('nextsync_hash');
        // One row per file. mtime/size are copied from oc_filecache at hash time so a change is detectable.
        $table->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
        $table->addColumn('sha1', Types::STRING, ['notnull' => false, 'length' => 40, 'default' => '']); // '' = could not hash
        $table->addColumn('mtime', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('size', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('hashed_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->setPrimaryKey(['fileid']);
        $table->addIndex(['sha1'], 'nextsync_hash_sha1');
        return $schema;
    }
}
