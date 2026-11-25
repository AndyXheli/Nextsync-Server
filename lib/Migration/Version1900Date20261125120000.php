<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Videos now get GPS and date taken from their metadata. Mark every already-hashed video as
 * "not read yet" so the background job (or occ nextsync:delta) reads each one once.
 */
class Version1900Date20261125120000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid')->from('nextsync_hash', 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->like('m.mimetype', $qb->createNamedParameter('video/%')))
            ->andWhere($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')));
        $ids = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $ids[] = (int)$row['fileid'];
        }
        $result->closeCursor();
        foreach (array_chunk($ids, 500) as $chunk) {
            $u = $this->db->getQueryBuilder();
            $u->update('nextsync_hash')
                ->set('exif_state', $u->createNamedParameter(0, IQueryBuilder::PARAM_INT))
                ->where($u->expr()->in('fileid', $u->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        if ($ids !== []) {
            $output->info('NextSync: ' . count($ids) . ' videos queued to read their location and date');
        }
    }
}
