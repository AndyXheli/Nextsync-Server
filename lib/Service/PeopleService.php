<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * People and things in the photos, as found by Nextcloud's Recognize app (which runs on this
 * server). NextSync only reads Recognize's results; renaming a person updates Recognize's name
 * for them, so the name is the same everywhere.
 *  - People: Recognize's face clusters (recognize_face_clusters / recognize_face_detections).
 *  - Tags: Nextcloud's visible collaborative tags on the user's photos (Recognize adds its
 *    object and scene tags there; tags people add by hand show up too).
 */
class PeopleService {
    private const CLUSTERS = 'recognize_face_clusters';
    private const DETECTIONS = 'recognize_face_detections';

    public function __construct(
        private IDBConnection $db,
        private IAppManager $appManager,
        private LibraryService $library,
    ) {
    }

    public function available(): bool {
        if (!$this->appManager->isInstalled('recognize')) {
            return false;
        }
        try {
            return $this->db->tableExists(self::CLUSTERS) && $this->db->tableExists(self::DETECTIONS);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The user's people, most photos first:
     * [{id, name, count, cover: {fileId, x, y, w, h}}] (x/y/w/h: the face's box, 0-1 of the photo).
     */
    public function people(string $userId): array {
        if (!$this->available()) {
            return [];
        }
        $shown = array_flip(array_map(static fn ($e) => $e[0], $this->library->viewEntries($userId, 'timeline')));
        $qb = $this->db->getQueryBuilder();
        $qb->select('c.id', 'c.title', 'd.file_id', 'd.x', 'd.y', 'd.width', 'd.height')
            ->from(self::CLUSTERS, 'c')
            ->innerJoin('c', self::DETECTIONS, 'd', $qb->expr()->eq('d.cluster_id', 'c.id'))
            ->where($qb->expr()->eq('c.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('d.user_id', $qb->createNamedParameter($userId)));
        $people = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $fid = (int)$r['file_id'];
            if (!isset($shown[$fid])) {
                continue;
            }
            $id = (int)$r['id'];
            if (!isset($people[$id])) {
                $people[$id] = ['id' => $id, 'name' => (string)$r['title'], 'files' => [], 'cover' => null, 'coverSize' => 0.0];
            }
            $people[$id]['files'][$fid] = true;
            // The biggest face makes the clearest cover.
            $size = (float)$r['width'] * (float)$r['height'];
            if ($size > $people[$id]['coverSize']) {
                $people[$id]['coverSize'] = $size;
                $people[$id]['cover'] = ['fileId' => $fid, 'x' => (float)$r['x'], 'y' => (float)$r['y'], 'w' => (float)$r['width'], 'h' => (float)$r['height']];
            }
        }
        $result->closeCursor();
        $out = [];
        foreach ($people as $p) {
            $out[] = ['id' => $p['id'], 'name' => $p['name'], 'count' => count($p['files']), 'cover' => $p['cover']];
        }
        usort($out, static fn ($a, $b) => [($a['name'] === '' ? 1 : 0), -$a['count']] <=> [($b['name'] === '' ? 1 : 0), -$b['count']]);
        return $out;
    }

    /** File ids with this person in them (the user's own people only). @throws FeedException */
    public function personFiles(string $userId, int $personId): array {
        if (!$this->available()) {
            throw new FeedException('People need the Recognize app', Http::STATUS_NOT_FOUND);
        }
        $this->ownCluster($userId, $personId);
        $qb = $this->db->getQueryBuilder();
        $qb->select('file_id')->from(self::DETECTIONS)
            ->where($qb->expr()->eq('cluster_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $out = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $out[] = (int)$id;
        }
        $result->closeCursor();
        return $out;
    }

    /** Faces of this person in one photo (for the viewer). */
    public function facesIn(string $userId, int $fileId): array {
        if (!$this->available()) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('c.id', 'c.title')->from(self::DETECTIONS, 'd')
            ->innerJoin('d', self::CLUSTERS, 'c', $qb->expr()->eq('c.id', 'd.cluster_id'))
            ->where($qb->expr()->eq('d.file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('d.user_id', $qb->createNamedParameter($userId)));
        $out = [];
        foreach ($qb->executeQuery()->fetchAll() as $r) {
            $out[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => (string)$r['title']];
        }
        return array_values($out);
    }

    /** @throws FeedException */
    public function rename(string $userId, int $personId, string $name): void {
        if (!$this->available()) {
            throw new FeedException('People need the Recognize app', Http::STATUS_NOT_FOUND);
        }
        $this->ownCluster($userId, $personId);
        $name = trim($name);
        if (mb_strlen($name) > 255) {
            throw new FeedException('Name is too long', Http::STATUS_BAD_REQUEST);
        }
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::CLUSTERS)->set('title', $qb->createNamedParameter($name))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    private function ownCluster(string $userId, int $personId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from(self::CLUSTERS)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        if ($qb->executeQuery()->fetchOne() === false) {
            throw new FeedException('Person not found', Http::STATUS_NOT_FOUND);
        }
    }

    // ------------------------------------------------------------------- tags

    /** Visible tags on the user's photos: [{id, name, count, cover}], most photos first. */
    public function tags(string $userId): array {
        $entries = $this->library->viewEntries($userId, 'timeline');
        $pos = [];
        foreach ($entries as $i => $e) {
            $pos[$e[0]] = $i;
        }
        $tags = [];
        foreach ($this->tagRows(null) as [$tagId, $name, $fid]) {
            if (!isset($pos[$fid])) {
                continue;
            }
            $tags[$tagId] ??= ['id' => $tagId, 'name' => $name, 'count' => 0, 'best' => PHP_INT_MAX];
            $tags[$tagId]['count']++;
            $tags[$tagId]['best'] = min($tags[$tagId]['best'], $pos[$fid]);
        }
        $out = [];
        foreach ($tags as $t) {
            $out[] = ['id' => $t['id'], 'name' => $t['name'], 'count' => $t['count'], 'cover' => $entries[$t['best']][0]];
        }
        usort($out, static fn ($a, $b) => $b['count'] <=> $a['count'] ?: strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    public function tagFiles(int $tagId): array {
        return array_map(static fn ($r) => $r[2], $this->tagRows($tagId));
    }

    /** [tagId, name, fileId] for visible tags on files. */
    private function tagRows(?int $tagId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('t.id', 't.name', 'm.objectid')
            ->from('systemtag_object_mapping', 'm')
            ->innerJoin('m', 'systemtag', 't', $qb->expr()->eq('t.id', 'm.systemtagid'))
            ->where($qb->expr()->eq('m.objecttype', $qb->createNamedParameter('files')))
            ->andWhere($qb->expr()->eq('t.visibility', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        if ($tagId !== null) {
            $qb->andWhere($qb->expr()->eq('t.id', $qb->createNamedParameter($tagId, IQueryBuilder::PARAM_INT)));
        }
        $out = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $out[] = [(int)$r['id'], (string)$r['name'], (int)$r['objectid']];
        }
        $result->closeCursor();
        return $out;
    }
}
