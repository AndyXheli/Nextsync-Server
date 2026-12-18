<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * People and things in the photos, as found by Nextcloud's Recognize app (which runs on this
 * server). Changes are made in Recognize's own tables the same way Recognize's own code makes
 * them, so they show up in Recognize and the Photos app too:
 *  - rename: the person's title (names must be unique, as Recognize requires);
 *  - merge: the other person's faces move to this person, and the empty person is deleted;
 *  - "not this person": the face is unassigned (Recognize may group it again later).
 * The face shown for a person is NextSync's own choice per user (Recognize has none).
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
        $qb->select('c.id', 'c.title', 'd.file_id', 'd.x', 'd.y', 'd.width', 'd.height')->selectAlias('d.id', 'det')
            ->from(self::CLUSTERS, 'c')
            ->innerJoin('c', self::DETECTIONS, 'd', $qb->expr()->eq('d.cluster_id', 'c.id'))
            ->where($qb->expr()->eq('c.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('d.user_id', $qb->createNamedParameter($userId)));
        $people = [];
        // Faces kept as covers, by detection id (they follow the face through merges and
        // Recognize regrouping): the ones the user picked win over the ones shown before.
        $chosen = array_flip($this->covers($userId, self::CHOSEN));
        $auto = array_flip($this->covers($userId, self::AUTO));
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
            // The face the user picked (the latest pick if a merge brought several), else the
            // face this person was shown with before, else the biggest face.
            $det = (int)$r['det'];
            $size = (float)$r['width'] * (float)$r['height'];
            if (isset($chosen[$det])) {
                $size = 2e9 + $chosen[$det];
            } elseif (isset($auto[$det])) {
                $size = 1e9 + $auto[$det];
            }
            if ($size > $people[$id]['coverSize']) {
                $people[$id]['coverSize'] = $size;
                $people[$id]['cover'] = ['detectionId' => (int)$r['det'], 'fileId' => $fid, 'x' => (float)$r['x'], 'y' => (float)$r['y'], 'w' => (float)$r['width'], 'h' => (float)$r['height']];
            }
        }
        $result->closeCursor();
        $out = [];
        $keep = [];
        foreach ($people as $p) {
            $out[] = ['id' => $p['id'], 'name' => $p['name'], 'count' => count($p['files']), 'cover' => $p['cover']];
            if ($p['cover'] !== null && $p['coverSize'] < 2e9) {
                $keep[] = $p['cover']['detectionId'];
            }
        }
        // Remember the faces shown, so a newly found bigger face doesn't swap the picture.
        $this->rememberAuto($userId, $keep);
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
        if ($name !== '') {
            $other = $this->clusterByTitle($userId, $name);
            if ($other !== null && $other !== $personId) {
                throw new FeedException('Someone is already called ' . $name . '. If it\'s the same person, merge them.', Http::STATUS_CONFLICT);
            }
        }
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::CLUSTERS)->set('title', $qb->createNamedParameter($name))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    private function clusterByTitle(string $userId, string $title): ?int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from(self::CLUSTERS)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('title', $qb->createNamedParameter($title)));
        $id = $qb->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /**
     * Every face of this person in the user's photos, biggest first:
     * [{detectionId, fileId, x, y, w, h}] (x/y/w/h: 0-1 of the photo). @throws FeedException
     */
    public function faces(string $userId, int $personId): array {
        if (!$this->available()) {
            throw new FeedException('People need the Recognize app', Http::STATUS_NOT_FOUND);
        }
        $this->ownCluster($userId, $personId);
        $shown = array_flip(array_map(static fn ($e) => $e[0], $this->library->index($userId)));
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'file_id', 'x', 'y', 'width', 'height')->from(self::DETECTIONS)
            ->where($qb->expr()->eq('cluster_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $out = [];
        foreach ($qb->executeQuery()->fetchAll() as $r) {
            if (!isset($shown[(int)$r['file_id']])) {
                continue;
            }
            $out[] = ['detectionId' => (int)$r['id'], 'fileId' => (int)$r['file_id'], 'x' => (float)$r['x'], 'y' => (float)$r['y'], 'w' => (float)$r['width'], 'h' => (float)$r['height']];
        }
        usort($out, static fn ($a, $b) => $b['w'] * $b['h'] <=> $a['w'] * $a['h']);
        return $out;
    }

    /** Use this face (one of the person's) as their picture. @throws FeedException */
    public function setCover(string $userId, int $personId, int $detectionId): void {
        $ids = array_column($this->faces($userId, $personId), 'detectionId');
        if (!in_array($detectionId, $ids, true)) {
            throw new FeedException('That face isn\'t one of this person\'s', Http::STATUS_BAD_REQUEST);
        }
        // One pick per person: drop their earlier picks, add this one as the latest.
        $this->dropCovers($userId, self::CHOSEN, $ids);
        $this->insertCovers($userId, self::CHOSEN, [$detectionId]);
    }

    /** Forget these faces as covers of one kind. */
    private function dropCovers(string $userId, int $kind, array $detectionIds): void {
        foreach (array_chunk(array_values(array_map('intval', $detectionIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete(self::COVERS)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('detection_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
    }

    /**
     * Faces kept as covers (table nextsync_face_covers, one row per face): picked by the user
     * (KIND_CHOSEN), or shown before and kept so the picture doesn't change (KIND_AUTO).
     */
    public const COVERS = 'nextsync_face_covers';
    public const KIND_CHOSEN = 1;
    public const KIND_AUTO = 2;
    private const CHOSEN = self::KIND_CHOSEN;
    private const AUTO = self::KIND_AUTO;

    /** Detection ids of one kind, oldest first. @return list<int> */
    private function covers(string $userId, int $kind): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('detection_id')->from(self::COVERS)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind, IQueryBuilder::PARAM_INT)))
            ->orderBy('pos', 'ASC');
        $out = [];
        $result = $qb->executeQuery();
        while (($d = $result->fetchOne()) !== false) {
            $out[] = (int)$d;
        }
        $result->closeCursor();
        return $out;
    }

    /** Add faces after the existing ones ($after: the highest pos so far; null = look it up). */
    private function insertCovers(string $userId, int $kind, array $ids, ?int $after = null): void {
        if ($after === null) {
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->max('pos'))->from(self::COVERS)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind, IQueryBuilder::PARAM_INT)));
            $after = (int)$qb->executeQuery()->fetchOne();
        }
        foreach ($ids as $id) {
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::COVERS)->values([
                'user_id' => $qb->createNamedParameter($userId),
                'kind' => $qb->createNamedParameter($kind, IQueryBuilder::PARAM_INT),
                'detection_id' => $qb->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT),
                'pos' => $qb->createNamedParameter(++$after, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
        }
    }

    private function rememberAuto(string $userId, array $shown): void {
        $set = array_flip($this->covers($userId, self::AUTO));
        $new = array_values(array_unique(array_filter(array_map('intval', $shown), static fn ($d) => !isset($set[$d]))));
        if ($new === []) {
            return;
        }
        $this->insertCovers($userId, self::AUTO, $new);
    }

    /** All of a user's kept faces (user deleted). */
    public function forgetUser(string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::COVERS)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
    }

    /**
     * Merge other people into this one: their faces move to this person and the now-empty
     * people are deleted, as Recognize does when faces are moved. If this person has no name,
     * they take the first merged person's name. @return int faces moved. @throws FeedException
     */
    public function merge(string $userId, int $personId, array $otherIds): int {
        if (!$this->available()) {
            throw new FeedException('People need the Recognize app', Http::STATUS_NOT_FOUND);
        }
        $this->ownCluster($userId, $personId);
        $others = array_values(array_unique(array_filter(array_map('intval', $otherIds), static fn ($i) => $i !== $personId)));
        if ($others === []) {
            throw new FeedException('Choose who to merge', Http::STATUS_BAD_REQUEST);
        }
        $names = [];
        foreach ($others as $o) {
            $this->ownCluster($userId, $o);
            $qb = $this->db->getQueryBuilder();
            $qb->select('title')->from(self::CLUSTERS)->where($qb->expr()->eq('id', $qb->createNamedParameter($o, IQueryBuilder::PARAM_INT)));
            $names[] = (string)$qb->executeQuery()->fetchOne();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('title')->from(self::CLUSTERS)->where($qb->expr()->eq('id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)));
        $title = (string)$qb->executeQuery()->fetchOne();
        // Faces before the merge, to keep the right picture afterwards.
        $targetFaces = $this->detectionIds($userId, [$personId]);
        $otherFaces = $this->detectionIds($userId, $others);
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $moved = $qb->update(self::DETECTIONS)
                ->set('cluster_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT))
                ->where($qb->expr()->in('cluster_id', $qb->createNamedParameter($others, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->executeStatement();
            $qb = $this->db->getQueryBuilder();
            $qb->delete(self::CLUSTERS)
                ->where($qb->expr()->in('id', $qb->createNamedParameter($others, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->executeStatement();
            $newName = $title === '' ? (array_values(array_filter($names, static fn ($n) => $n !== ''))[0] ?? '') : '';
            if ($newName !== '') {
                $qb = $this->db->getQueryBuilder();
                $qb->update(self::CLUSTERS)->set('title', $qb->createNamedParameter($newName))
                    ->where($qb->expr()->eq('id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        // The picture stays the one this person had: their picked face if any (the merged people's
        // picks are dropped), else a merged person's picked face, else the face they were shown
        // with (the merged people's shown faces are forgotten).
        $targetPicked = array_intersect($this->covers($userId, self::CHOSEN), $targetFaces) !== [];
        if ($targetPicked) {
            $this->dropCovers($userId, self::CHOSEN, $otherFaces);
        }
        $this->dropCovers($userId, self::AUTO, $otherFaces);
        return $moved;
    }

    /** "Not this person": unassign this person's faces in these photos. @return int faces removed */
    public function removeFaces(string $userId, int $personId, array $fileIds): int {
        if (!$this->available()) {
            throw new FeedException('People need the Recognize app', Http::STATUS_NOT_FOUND);
        }
        $this->ownCluster($userId, $personId);
        $ids = array_values(array_unique(array_map('intval', $fileIds)));
        if ($ids === []) {
            return 0;
        }
        $n = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $n += $qb->update(self::DETECTIONS)
                ->set('cluster_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->where($qb->expr()->eq('cluster_id', $qb->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        return $n;
    }

    /** Detection ids of these people's faces. @return list<int> */
    private function detectionIds(string $userId, array $personIds): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from(self::DETECTIONS)
            ->where($qb->expr()->in('cluster_id', $qb->createNamedParameter($personIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $out = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $out[] = (int)$id;
        }
        $result->closeCursor();
        return $out;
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
