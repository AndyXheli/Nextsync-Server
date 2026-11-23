<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * verified = 0: fingerprint taken from the upload's OC-Checksum header, usable right away,
 * waiting for the server to read the file and confirm it. Existing rows are server-computed (1).
 */
class Version1400Date20261123200000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('verified')) {
            return null;
        }
        $table->addColumn('verified', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
        return $schema;
    }
}
