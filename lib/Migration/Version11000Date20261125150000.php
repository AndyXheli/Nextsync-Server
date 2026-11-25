<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * NextSync reads everything itself from 1.10.0: add width/height, and mark every hashed file
 * "not read yet" so the background job reads each once more (only the start of a photo or the
 * metadata box of a video, never the whole file) to fill them in.
 */
class Version11000Date20261125150000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('width')) {
            return null;
        }
        $table->addColumn('width', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('height', Types::INTEGER, ['notnull' => false]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $n = $qb->update('nextsync_hash')
            ->set('exif_state', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->neq('sha1', $qb->createNamedParameter('')))
            ->executeStatement();
        if ($n > 0) {
            $output->info("NextSync: $n photos and videos queued for a one-time size/location read");
        }
    }
}
