<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Live Photo pairs: a photo and a video in the same folder with the same base name
 * (IMG_1234.HEIC + IMG_1234.MOV; iPhone exports also use IMG_1234_HEVC.MOV).
 */
class LivePhotoService {
    public function __construct(private IDBConnection $db) {
    }

    /** "IMG_1234.HEIC" and "IMG_1234_HEVC.MOV" -> "img_1234". */
    public static function stem(string $name): string {
        $dot = strrpos($name, '.');
        $stem = strtolower($dot === false ? $name : substr($name, 0, $dot));
        return (string)preg_replace('/_hevc$/', '', $stem);
    }

    /**
     * Partner file id for each of these files (which must be in the same folder as their partner).
     * @param list<array{fileid:int|string, parent:int|string, name:string, mimetype:string}> $rows
     * @return array<int,int> fileid => partner fileid
     */
    public function peers(array $rows): array {
        $parents = array_values(array_unique(array_map(static fn ($r) => (int)$r['parent'], $rows)));
        if ($parents === []) {
            return [];
        }
        $groups = []; // parent|stem => ['image' => id, 'video' => id]
        foreach (array_chunk($parents, 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.fileid', 'f.parent', 'f.name', 'm.mimetype')
                ->from('filecache', 'f')
                ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                ->where($qb->expr()->in('f.parent', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->orX(
                    $qb->expr()->like('m.mimetype', $qb->createNamedParameter('image/%')),
                    $qb->expr()->like('m.mimetype', $qb->createNamedParameter('video/%')),
                ));
            $result = $qb->executeQuery();
            while (($r = $result->fetch()) !== false) {
                $kind = str_starts_with((string)$r['mimetype'], 'video/') ? 'video' : 'image';
                $key = $r['parent'] . '|' . self::stem((string)$r['name']);
                // More than one photo or video with the same name: not a clear pair, skip it.
                $groups[$key][$kind] = isset($groups[$key][$kind]) ? -1 : (int)$r['fileid'];
            }
            $result->closeCursor();
        }
        $out = [];
        foreach ($groups as $g) {
            $img = $g['image'] ?? 0;
            $vid = $g['video'] ?? 0;
            if ($img > 0 && $vid > 0) {
                $out[$img] = $vid;
                $out[$vid] = $img;
            }
        }
        return $out;
    }

    /**
     * Partners of these files, looked up from the file cache (for change logging: when one half
     * of a pair is added, moved or deleted, the other half's livePhotoPeer changes too).
     * @param int[] $fileIds
     * @return int[]
     */
    public function partnersOf(array $fileIds): array {
        if ($fileIds === []) {
            return [];
        }
        $rows = [];
        foreach (array_chunk(array_values(array_unique($fileIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.fileid', 'f.parent', 'f.name', 'm.mimetype')
                ->from('filecache', 'f')
                ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
                ->where($qb->expr()->in('f.fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while (($r = $result->fetch()) !== false) {
                $rows[] = $r;
            }
            $result->closeCursor();
        }
        $peers = $this->peers($rows);
        $out = [];
        foreach ($rows as $r) {
            if (isset($peers[(int)$r['fileid']])) {
                $out[] = $peers[(int)$r['fileid']];
            }
        }
        return array_values(array_diff(array_unique($out), $fileIds));
    }

    /** Siblings with the same base name as a name that is gone (deleted or moved away). */
    public function siblingsNamed(int $parent, string $name): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.name')->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->eq('f.parent', $qb->createNamedParameter($parent, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->like('m.mimetype', $qb->createNamedParameter('image/%')),
                $qb->expr()->like('m.mimetype', $qb->createNamedParameter('video/%')),
            ));
        $stem = self::stem($name);
        $out = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            if (self::stem((string)$r['name']) === $stem && (string)$r['name'] !== $name) {
                $out[] = (int)$r['fileid'];
            }
        }
        $result->closeCursor();
        return $out;
    }
}
