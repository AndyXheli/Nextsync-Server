<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Http;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;

/**
 * Albums: a named set of the owner's own photos and videos. The owner can share an album with
 * other users of this server (they can look, not change it) and with anyone through a public link.
 */
class AlbumService {
    public const ALBUMS = 'nextsync_albums';
    public const FILES = 'nextsync_album_files';
    public const SHARES = 'nextsync_album_shares';
    private const NAME_MAX = 255;

    public function __construct(
        private IDBConnection $db,
        private LibraryService $library,
        private IUserManager $userManager,
        private ISecureRandom $random,
    ) {
    }

    // ------------------------------------------------------------------- reading

    public function find(int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::ALBUMS)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $qb->executeQuery()->fetch();
        return $row === false ? null : $row;
    }

    public function findByToken(string $token): ?array {
        if (!preg_match('/^[A-Za-z0-9]{16,32}$/', $token)) {
            return null;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::ALBUMS)->where($qb->expr()->eq('link_token', $qb->createNamedParameter($token)));
        $row = $qb->executeQuery()->fetch();
        return $row === false ? null : $row;
    }

    /**
     * The album if $userId may see it: their own, or shared with them.
     * @throws FeedException 404 otherwise
     */
    public function readable(string $userId, int $id): array {
        $album = $this->find($id);
        if ($album !== null && ($album['user_id'] === $userId || in_array($userId, $this->shareUsers($id), true))) {
            return $album;
        }
        throw new FeedException('Album not found', Http::STATUS_NOT_FOUND);
    }

    /** @throws FeedException 404 unless it's the user's own album */
    public function owned(string $userId, int $id): array {
        $album = $this->find($id);
        if ($album === null || $album['user_id'] !== $userId) {
            throw new FeedException('Album not found', Http::STATUS_NOT_FOUND);
        }
        return $album;
    }

    /** The user's albums and the albums shared with them. */
    public function listFor(string $userId): array {
        $own = $this->albumsWhere('user_id', $userId);
        $qb = $this->db->getQueryBuilder();
        $qb->select('a.*')->from(self::ALBUMS, 'a')
            ->innerJoin('a', self::SHARES, 's', $qb->expr()->eq('s.album_id', 'a.id'))
            ->where($qb->expr()->eq('s.user_id', $qb->createNamedParameter($userId)));
        $shared = $qb->executeQuery()->fetchAll();
        $sort = static fn ($a, $b) => ($b['end'] ?? 0) <=> ($a['end'] ?? 0) ?: strnatcasecmp($a['name'], $b['name']);
        $ownOut = array_map(fn ($a) => $this->summary($a, $userId), $own);
        $sharedOut = array_map(fn ($a) => $this->summary($a, $userId), $shared);
        usort($ownOut, $sort);
        usort($sharedOut, $sort);
        return ['own' => $ownOut, 'shared' => $sharedOut];
    }

    private function albumsWhere(string $col, string $value): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::ALBUMS)->where($qb->expr()->eq($col, $qb->createNamedParameter($value)));
        return $qb->executeQuery()->fetchAll();
    }

    /** Index entries of the album's photos (from its owner's library), newest first. */
    public function entries(array $album): array {
        return LibraryService::onlyIds($this->library->index((string)$album['user_id']), $this->fileIds((int)$album['id']));
    }

    public function fileIds(int $albumId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid')->from(self::FILES)->where($qb->expr()->eq('album_id', $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT)));
        $out = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $out[] = (int)$id;
        }
        $result->closeCursor();
        return $out;
    }

    public function contains(array $album, int $fileId): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid')->from(self::FILES)
            ->where($qb->expr()->eq('album_id', $qb->createNamedParameter((int)$album['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        return $qb->executeQuery()->fetchOne() !== false;
    }

    public function summary(array $album, ?string $viewer, bool $public = false): array {
        $entries = $this->entries($album);
        $cover = $album['cover'] === null ? null : (int)$album['cover'];
        $ids = array_map(static fn ($e) => $e[0], $entries);
        if ($cover === null || !in_array($cover, $ids, true)) {
            $cover = $ids[0] ?? null;
        }
        $owner = (string)$album['user_id'];
        $isOwner = $viewer === $owner;
        $out = [
            'id' => (int)$album['id'],
            'name' => (string)$album['name'],
            'count' => count($entries),
            'cover' => $cover,
            'start' => $entries === [] ? null : end($entries)[1],
            'end' => $entries === [] ? null : $entries[0][1],
            'updated' => (int)$album['updated_at'],
        ];
        if (!$public) {
            $out['owner'] = $owner;
            $out['ownerName'] = $this->userManager->getDisplayName($owner) ?? $owner;
            $out['shares'] = $isOwner ? array_map(fn ($u) => ['user' => $u, 'name' => $this->userManager->getDisplayName($u) ?? $u], $this->shareUsers((int)$album['id'])) : null;
            $out['link'] = $isOwner ? $album['link_token'] : null;
            // Everyone the album is shared with, for the avatars under its title (the owner and
            // the people it's shared with see this; public links don't).
            $out['members'] = array_map(fn ($u) => ['id' => $u, 'type' => 'user', 'name' => $this->userManager->getDisplayName($u) ?? $u], $this->shareUsers((int)$album['id']));
        }
        return $out;
    }

    public function shareUsers(int $albumId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id')->from(self::SHARES)->where($qb->expr()->eq('album_id', $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT)));
        $out = [];
        $result = $qb->executeQuery();
        while (($u = $result->fetchOne()) !== false) {
            $out[] = (string)$u;
        }
        $result->closeCursor();
        sort($out);
        return $out;
    }

    // ------------------------------------------------------------------- changing

    /** @throws FeedException */
    public function create(string $userId, string $name, array $fileIds = []): array {
        $name = self::cleanName($name);
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::ALBUMS)->values([
            'user_id' => $qb->createNamedParameter($userId),
            'name' => $qb->createNamedParameter($name),
            'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        $id = $qb->getLastInsertId();
        if ($fileIds !== []) {
            $this->addFiles($userId, $id, $fileIds);
        }
        return $this->summary($this->owned($userId, $id), $userId);
    }

    /** @throws FeedException */
    public function update(string $userId, int $id, ?string $name, ?int $cover): array {
        $this->owned($userId, $id);
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::ALBUMS)->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
        if ($name !== null) {
            $qb->set('name', $qb->createNamedParameter(self::cleanName($name)));
        }
        if ($cover !== null) {
            if (!in_array($cover, $this->fileIds($id), true)) {
                throw new FeedException('The cover must be in the album', Http::STATUS_BAD_REQUEST);
            }
            $qb->set('cover', $qb->createNamedParameter($cover, IQueryBuilder::PARAM_INT));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        return $this->summary($this->owned($userId, $id), $userId);
    }

    /** Deletes the album only; the photos stay where they are. */
    public function delete(string $userId, int $id): void {
        $this->owned($userId, $id);
        $this->deleteAlbum($id);
    }

    private function deleteAlbum(int $id): void {
        foreach ([self::FILES, self::SHARES] as $t) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($t)->where($qb->expr()->eq('album_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::ALBUMS)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    /** Adds the owner's own photos/videos (anything else is ignored). @return int added */
    public function addFiles(string $userId, int $id, array $fileIds): int {
        $this->owned($userId, $id);
        $own = $this->library->ownFiles($userId, $fileIds);
        $have = array_flip($this->fileIds($id));
        $now = time();
        $added = 0;
        foreach ($own as $fid) {
            if (isset($have[$fid])) {
                continue;
            }
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::FILES)->values([
                'album_id' => $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                'fileid' => $qb->createNamedParameter($fid, IQueryBuilder::PARAM_INT),
                'added_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $added++;
        }
        $this->touch($id);
        return $added;
    }

    public function removeFiles(string $userId, int $id, array $fileIds): int {
        $this->owned($userId, $id);
        $n = 0;
        foreach (array_chunk(array_map('intval', $fileIds), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $n += $qb->delete(self::FILES)
                ->where($qb->expr()->eq('album_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        $this->touch($id);
        return $n;
    }

    /** Share with exactly these users (replaces the list). Unknown users and the owner are rejected. */
    public function setShares(string $userId, int $id, array $users): array {
        $this->owned($userId, $id);
        $want = [];
        foreach ($users as $u) {
            $u = (string)$u;
            if ($u === $userId) {
                continue;
            }
            if (!$this->userManager->userExists($u)) {
                throw new FeedException('Unknown user: ' . $u, Http::STATUS_BAD_REQUEST);
            }
            $want[$u] = true;
        }
        $have = array_flip($this->shareUsers($id));
        foreach (array_keys($have) as $u) {
            if (!isset($want[$u])) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete(self::SHARES)
                    ->where($qb->expr()->eq('album_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($u)))
                    ->executeStatement();
            }
        }
        foreach (array_keys($want) as $u) {
            if (!isset($have[$u])) {
                $qb = $this->db->getQueryBuilder();
                $qb->insert(self::SHARES)->values([
                    'album_id' => $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                    'user_id' => $qb->createNamedParameter($u),
                    'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            }
        }
        $this->touch($id);
        return $this->summary($this->owned($userId, $id), $userId);
    }

    /** Leave an album someone shared with you. */
    public function leave(string $userId, int $id): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::SHARES)
            ->where($qb->expr()->eq('album_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->executeStatement();
    }

    /** Create the public link (or keep the existing one). */
    public function createLink(string $userId, int $id): array {
        $album = $this->owned($userId, $id);
        if ($album['link_token'] === null || $album['link_token'] === '') {
            $qb = $this->db->getQueryBuilder();
            $qb->update(self::ALBUMS)
                ->set('link_token', $qb->createNamedParameter($this->random->generate(24, ISecureRandom::CHAR_ALPHANUMERIC)))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
        return $this->summary($this->owned($userId, $id), $userId);
    }

    public function deleteLink(string $userId, int $id): array {
        $this->owned($userId, $id);
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::ALBUMS)->set('link_token', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return $this->summary($this->owned($userId, $id), $userId);
    }

    private function touch(int $id): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::ALBUMS)->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    /** @throws FeedException */
    private static function cleanName(string $name): string {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new FeedException('Album name must be 1-' . self::NAME_MAX . ' characters', Http::STATUS_BAD_REQUEST);
        }
        return $name;
    }

    // ------------------------------------------------------------------- upkeep

    /** Album entries for files that no longer exist. */
    public function cleanup(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('a.album_id', 'a.fileid')->from(self::FILES, 'a')
            ->leftJoin('a', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'a.fileid'))
            ->where($qb->expr()->isNull('f.fileid'))
            ->setMaxResults(10000);
        $rows = $qb->executeQuery()->fetchAll();
        foreach ($rows as $r) {
            $del = $this->db->getQueryBuilder();
            $del->delete(self::FILES)
                ->where($del->expr()->eq('album_id', $del->createNamedParameter((int)$r['album_id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($del->expr()->eq('fileid', $del->createNamedParameter((int)$r['fileid'], IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
        return count($rows);
    }

    /** A user was deleted: their albums go, and they leave albums shared with them. */
    public function deleteUser(string $userId): void {
        foreach ($this->albumsWhere('user_id', $userId) as $a) {
            $this->deleteAlbum((int)$a['id']);
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::SHARES)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
    }
}
