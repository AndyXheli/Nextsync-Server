<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Blurred placeholders for the media feed. The value is always Nextcloud's own (files metadata
 * key "blurhash", made by Nextcloud 28+ for images it can preview); nothing is computed here.
 * A copy of the last value sent is kept in our table so that when Nextcloud adds or changes one,
 * the item goes through the feed again.
 */
class BlurhashService {
    public const KEY = 'blurhash';
    /** appconfig: fileid the one-time pass has reached, or -1 when done. */
    public const BACKFILL_KEY = 'blurhash_backfill_after';
    private const BATCH = 1000;

    public function __construct(
        private IFilesMetadataManager $metadata,
        private IDBConnection $db,
        private MediaTypes $media,
        private IAppConfig $config,
        private ChangeLogService $changes,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Nextcloud's blurhash for each image (null when it has none yet). Videos are never looked up.
     * @param array<int,string> $mimes fileId => mimetype
     * @param array<int,?string> $copies fileId => our stored copy, used if Nextcloud's isn't saved yet
     * @return array<int,?string>
     */
    public function forFiles(array $mimes, array $copies = []): array {
        $ids = array_keys(array_filter($mimes, static fn ($m) => str_starts_with((string)$m, 'image/')));
        $out = array_fill_keys(array_keys($mimes), null);
        foreach (array_chunk($ids, 500) as $chunk) {
            try {
                $all = $this->metadata->getMetadataForFiles($chunk);
            } catch (\Throwable $e) {
                $this->logger->warning('NextSync: could not read blurhash metadata: ' . $e->getMessage(), ['app' => 'nextsync']);
                $all = [];
            }
            foreach ($chunk as $id) {
                $meta = $all[$id] ?? null;
                $value = $meta !== null && $meta->hasKey(self::KEY) ? trim($meta->getString(self::KEY)) : '';
                $out[$id] = $value !== '' ? $value : (($copies[$id] ?? '') !== '' ? $copies[$id] : null);
            }
        }
        return $out;
    }

    /**
     * Nextcloud just made (or remade) a blurhash for a file: if it differs from the one we last
     * sent, keep the new one and send the item through the feed again. Files we haven't hashed
     * yet are skipped; they go through the feed with their blurhash when they're hashed.
     */
    public function seen(int $fileId, string $value): void {
        $value = trim($value);
        $qb = $this->db->getQueryBuilder();
        $qb->select('blurhash')->from(HashService::TABLE)
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        $row = $qb->executeQuery()->fetch();
        if ($row === false || (string)$row['blurhash'] === $value) {
            return;
        }
        $this->store([$fileId => $value]);
        $this->changes->logCurrent([$fileId], [], false);
    }

    /** @param array<int,string> $values */
    private function store(array $values): void {
        foreach ($values as $id => $v) {
            $qb = $this->db->getQueryBuilder();
            $qb->update(HashService::TABLE)
                ->set('blurhash', $qb->createNamedParameter($v === '' ? null : $v))
                ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
    }

    /** One-time pass still to do? */
    public function backfillPending(): bool {
        return $this->config->getValueInt('nextsync', self::BACKFILL_KEY, -1) >= 0;
    }

    /**
     * One-time pass after the upgrade: every hashed image that already has a Nextcloud blurhash
     * is stored and sent through the feed as a change. Runs in batches; resumes where it left off.
     * @return int items sent as changes
     */
    public function backfill(int $seconds): int {
        $start = time();
        $sent = 0;
        while ($this->backfillPending() && time() - $start < $seconds) {
            $after = $this->config->getValueInt('nextsync', self::BACKFILL_KEY, -1);
            $qb = $this->db->getQueryBuilder();
            $qb->select('h.fileid', 'h.blurhash', 'm.mimetype')
                ->from(HashService::TABLE, 'h')
                ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
                ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                ->where($qb->expr()->gt('h.fileid', $qb->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
                ->andWhere($this->media->where($qb, 'f', 'image'))
                ->orderBy('h.fileid', 'ASC')
                ->setMaxResults(self::BATCH);
            $rows = $qb->executeQuery()->fetchAll();
            if ($rows === []) {
                $this->config->setValueInt('nextsync', self::BACKFILL_KEY, -1);
                break;
            }
            $mimes = $copies = [];
            foreach ($rows as $r) {
                $mimes[(int)$r['fileid']] = (string)$r['mimetype'];
                $copies[(int)$r['fileid']] = $r['blurhash'] === null ? '' : (string)$r['blurhash'];
            }
            $changed = [];
            foreach ($this->forFiles($mimes) as $id => $value) {
                if ($value !== null && $value !== $copies[$id]) {
                    $changed[$id] = $value;
                }
            }
            if ($changed !== []) {
                $this->store($changed);
                $this->changes->logCurrent(array_keys($changed), [], false);
                $sent += count($changed);
            }
            $this->config->setValueInt('nextsync', self::BACKFILL_KEY, (int)end($rows)['fileid']);
        }
        return $sent;
    }
}
