<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.22.7: each user's worked-out memories (trips, years, days) are kept here and only worked out
 * again when their photos change, instead of on every visit.
 */
class Version12207Date20261229000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('nextsync_memories')) {
            $t = $schema->createTable('nextsync_memories');
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            // What the memories were built from: rules version, time zone and the photos' fingerprint.
            $t->addColumn('version', Types::STRING, ['notnull' => true, 'length' => 255]);
            // The worked-out memories, as JSON.
            $t->addColumn('data', Types::TEXT, ['notnull' => true]);
            $t->addColumn('built_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['user_id']);
        }
        return $schema;
    }
}
