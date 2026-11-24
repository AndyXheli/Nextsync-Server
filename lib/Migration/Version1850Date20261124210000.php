<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCA\NextSync\Service\HashService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Only users' own folders are handled from 1.8.5 on: drop stored hashes of files on external
 * storage, group folders or anywhere outside a user's files/.
 */
class Version1850Date20261124210000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'f.path', 's.id')->from('nextsync_hash', 'h')
            ->leftJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->leftJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'));
        $drop = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $own = $row['id'] !== null && HashService::ownerFromStorageId((string)$row['id']) !== ''
                && str_starts_with((string)$row['path'], 'files/');
            if (!$own) {
                $drop[] = (int)$row['fileid'];
            }
        }
        $result->closeCursor();
        foreach (array_chunk($drop, 500) as $chunk) {
            $del = $this->db->getQueryBuilder();
            $del->delete('nextsync_hash')
                ->where($del->expr()->in('fileid', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        if ($drop !== []) {
            $output->info('NextSync: removed ' . count($drop) . ' hashes of files outside users\' own folders');
        }
    }
}
