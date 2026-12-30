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
 * 1.22.7: screenshots. exif_screenshot = 1 when the photo's details say it's a screenshot (iPhone
 * writes "Screenshot" in the EXIF comment). Existing PNG files get a one-time read of their first
 * bytes (exif_state 0) to find it; screenshots named or filed as such are found by the index.
 */
class Version12207Date20261230000000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('exif_screenshot')) {
            return null;
        }
        $table->addColumn('exif_screenshot', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('mimetypes')->where($qb->expr()->eq('mimetype', $qb->createNamedParameter('image/png')));
        $mime = $qb->executeQuery()->fetchOne();
        if ($mime === false) {
            return;
        }
        $total = 0;
        $after = 0;
        do {
            $q = $this->db->getQueryBuilder();
            $q->select('h.fileid')->from('nextsync_hash', 'h')
                ->innerJoin('h', 'filecache', 'f', $q->expr()->eq('f.fileid', 'h.fileid'))
                ->where($q->expr()->eq('f.mimetype', $q->createNamedParameter((int)$mime, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gt('h.fileid', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->neq('h.sha1', $q->createNamedParameter('')))
                ->orderBy('h.fileid')->setMaxResults(1000);
            $ids = array_map('intval', $q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
            if ($ids) {
                $u = $this->db->getQueryBuilder();
                $u->update('nextsync_hash')->set('exif_state', $u->createNamedParameter(0, IQueryBuilder::PARAM_INT))
                    ->where($u->expr()->in('fileid', $u->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->executeStatement();
                $total += count($ids);
                $after = end($ids);
            }
        } while (count($ids) === 1000);
        if ($total > 0) {
            $output->info("NextSync: $total PNG images queued for a one-time screenshot check");
        }
    }
}
