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
use Psr\Log\LoggerInterface;

/**
 * 1.20.1-beta.5:
 * - nextsync_queue: files waiting for a fingerprint, worked through by one background job
 *   (before, every upload added its own job to Nextcloud's job list).
 * - nextsync_face_covers: the faces kept as people's pictures, which were a list in each user's
 *   settings. Moved over once.
 */
class Version12002Date20261218000000 extends SimpleMigrationStep {
    public function __construct(
        private IDBConnection $db,
        private LoggerInterface $logger,
    ) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('nextsync_queue')) {
            $t = $schema->createTable('nextsync_queue');
            $t->addColumn('fileid', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('added_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['fileid']);
            $t->addIndex(['added_at'], 'nextsync_queue_added');
        }
        if (!$schema->hasTable('nextsync_face_covers')) {
            $t = $schema->createTable('nextsync_face_covers');
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            // 1 = picked by the user, 2 = shown automatically (kept so it doesn't change)
            $t->addColumn('kind', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
            $t->addColumn('detection_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            // order: later wins
            $t->addColumn('pos', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['user_id', 'kind', 'detection_id']);
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        try {
            $moved = $this->moveCovers();
            if ($moved > 0) {
                $output->info('NextSync: moved ' . $moved . ' face picture(s) to their own table');
            }
        } catch (\Throwable $e) {
            // People fall back to their biggest face; nothing else is affected.
            $this->logger->warning('NextSync: could not move face pictures: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    private function moveCovers(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('userid', 'configkey', 'configvalue')->from('preferences')
            ->where($qb->expr()->eq('appid', $qb->createNamedParameter('nextsync')))
            ->andWhere($qb->expr()->in('configkey', $qb->createNamedParameter(['face_covers', 'face_covers_auto'], IQueryBuilder::PARAM_STR_ARRAY)));
        $rows = $qb->executeQuery()->fetchAll();
        $n = 0;
        foreach ($rows as $r) {
            $kind = $r['configkey'] === 'face_covers' ? 1 : 2;
            $raw = json_decode((string)$r['configvalue'], true);
            if (is_array($raw)) {
                if (!array_is_list($raw)) {
                    ksort($raw); // old {personId: detectionId}
                }
                $pos = 0;
                foreach (array_unique(array_map('intval', array_values($raw))) as $det) {
                    if ($det <= 0) {
                        continue;
                    }
                    $ins = $this->db->getQueryBuilder();
                    $ins->insert('nextsync_face_covers')->values([
                        'user_id' => $ins->createNamedParameter((string)$r['userid']),
                        'kind' => $ins->createNamedParameter($kind, IQueryBuilder::PARAM_INT),
                        'detection_id' => $ins->createNamedParameter($det, IQueryBuilder::PARAM_INT),
                        'pos' => $ins->createNamedParameter(++$pos, IQueryBuilder::PARAM_INT),
                    ]);
                    try {
                        $ins->executeStatement();
                        $n++;
                    } catch (\Throwable $e) {
                        // already there (migration ran before)
                    }
                }
            }
            $del = $this->db->getQueryBuilder();
            $del->delete('preferences')
                ->where($del->expr()->eq('userid', $del->createNamedParameter((string)$r['userid'])))
                ->andWhere($del->expr()->eq('appid', $del->createNamedParameter('nextsync')))
                ->andWhere($del->expr()->eq('configkey', $del->createNamedParameter((string)$r['configkey'])))
                ->executeStatement();
        }
        return $n;
    }
}
