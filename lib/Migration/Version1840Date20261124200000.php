<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Why a file could not be hashed: "unreachable" (no user can see it), "skipped" (not a user's
 * photo/video), or "read: <error>". Failures recorded before this existed have no reason, so
 * they are cleared and tried again by the background job.
 */
class Version1840Date20261124200000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('fail_reason')) {
            return null;
        }
        $table->addColumn('fail_reason', Types::STRING, ['notnull' => false, 'length' => 255]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('nextsync_hash')
            ->where($qb->expr()->eq('sha1', $qb->createNamedParameter('')))
            ->executeStatement();
    }
}
