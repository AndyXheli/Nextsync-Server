<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.22.6: fingerprints of files in the trash are kept here, so a restored photo gets its
 * fingerprint back at once instead of being fingerprinted again.
 */
class Version12206Date20261227000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('nextsync_hash_trash')) {
            $t = $schema->createTable('nextsync_hash_trash');
            $t->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            // The file's nextsync_hash row, as JSON.
            $t->addColumn('data', Types::TEXT, ['notnull' => true]);
            $t->addColumn('trashed_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['fileid']);
        }
        return $schema;
    }
}
