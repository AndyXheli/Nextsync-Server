<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * EXIF GPS and date taken, read while hashing. exif_state: 0 = not read yet (existing images get
 * read once by the background job), 1 = read (values may still be null if the image has none).
 */
class Version1600Date20261124180000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('exif_state')) {
            return null;
        }
        $table->addColumn('exif_lat', Types::FLOAT, ['notnull' => false]);
        $table->addColumn('exif_lon', Types::FLOAT, ['notnull' => false]);
        $table->addColumn('exif_taken', Types::BIGINT, ['notnull' => false]);
        $table->addColumn('exif_state', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        return $schema;
    }
}
