<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCA\NextSync\BackgroundJob\HashQueueJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Files waiting for a fingerprint after an upload, copy or restore. One background job works
 * through them in batches, instead of one job per file in Nextcloud's job list.
 */
class HashQueue {
    public const TABLE = 'nextsync_queue';

    public function __construct(
        private IDBConnection $db,
        private IJobList $jobList,
    ) {
    }

    /** Queue files and make sure the job is scheduled (the job list keeps one entry). */
    public function add(array $fileIds): void {
        $now = time();
        $any = false;
        foreach (array_unique(array_map('intval', $fileIds)) as $id) {
            if ($id <= 0) {
                continue;
            }
            $this->db->insertIgnoreConflict(self::TABLE, ['fileid' => $id, 'added_at' => $now]);
            $any = true;
        }
        if ($any) {
            $this->jobList->add(HashQueueJob::class);
        }
    }

    /** The oldest queued file ids. */
    public function next(int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid')->from(self::TABLE)->orderBy('added_at')->addOrderBy('fileid')->setMaxResults($limit);
        $out = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $out[] = (int)$id;
        }
        $result->closeCursor();
        return $out;
    }

    public function remove(array $fileIds): void {
        foreach (array_chunk(array_map('intval', $fileIds), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete(self::TABLE)->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
        }
    }

    public function count(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*'))->from(self::TABLE);
        return (int)$qb->executeQuery()->fetchOne();
    }
}
