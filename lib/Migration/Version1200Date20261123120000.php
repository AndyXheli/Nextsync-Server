<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCA\NextSync\Service\HashService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Hashes are now kept per user: add the owner column and fill it for existing rows. */
class Version1200Date20261123120000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nextsync_hash');
        if ($table->hasColumn('user_id')) {
            return null;
        }
        $table->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
        $table->addIndex(['user_id', 'sha1'], 'nextsync_hash_user_sha1');
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 's.id')->from('nextsync_hash', 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'));
        $result = $qb->executeQuery();
        $update = $this->db->getQueryBuilder();
        $update->update('nextsync_hash')
            ->set('user_id', $update->createParameter('uid'))
            ->where($update->expr()->eq('fileid', $update->createParameter('fid')));
        while (($row = $result->fetch()) !== false) {
            $update->setParameter('uid', HashService::ownerFromStorageId((string)$row['id']))
                ->setParameter('fid', (int)$row['fileid'], IQueryBuilder::PARAM_INT)
                ->executeStatement();
        }
        $result->closeCursor();
    }
}
