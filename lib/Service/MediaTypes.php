<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;

/**
 * "Is a photo or video" as a filter on the file cache's mimepart column (the id of "image" or
 * "video"), so the database can use the file cache's own (storage, mimepart) index instead of
 * reading every file and comparing type names.
 */
class MediaTypes {
    /** @var array<string, list<int>> */
    private array $ids = [];

    public function __construct(
        private IMimeTypeLoader $mimeTypes,
    ) {
    }

    /** Mimepart ids for the given parts ("image", "video") that exist on this server. */
    public function ids(string ...$parts): array {
        $key = implode(',', $parts);
        if (!isset($this->ids[$key])) {
            $ids = [];
            foreach ($parts as $part) {
                if ($this->mimeTypes->exists($part)) {
                    $ids[] = $this->mimeTypes->getId($part);
                }
            }
            $this->ids[$key] = $ids;
        }
        return $this->ids[$key];
    }

    /** `<alias>.mimepart IN (image, video)` (or only the parts given). */
    public function where(IQueryBuilder $qb, string $alias = 'f', string ...$parts): string {
        $ids = $this->ids(...($parts === [] ? ['image', 'video'] : $parts));
        // None on this server yet: match nothing (ids are never negative).
        return $qb->expr()->in($alias . '.mimepart', $qb->createNamedParameter($ids === [] ? [-1] : $ids, IQueryBuilder::PARAM_INT_ARRAY));
    }
}
