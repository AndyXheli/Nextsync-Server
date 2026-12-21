<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Albums made in Nextcloud's Photos app, shown in NextSync too. Read from the Photos app's own
 * tables, so they're always the same in both apps:
 *   photos_albums (album_id, name, user, created, location, last_added_photo[, filters])
 *   photos_albums_files (album_file_id, album_id, file_id, added, owner)
 *   photos_albums_collabs (album_id, collaborator_id, collaborator_type: 0 user, 1 group, 3 link)
 *
 * NextSync only reads these tables (except for smart albums, which the server fills itself). Every change (create, rename, delete, add or remove photos,
 * share, public link) is made in the browser through the Photos app's own WebDAV album API
 * (/remote.php/dav/photos/<user>/albums/...), so the Photos app stays in charge of its albums.
 * Albums filled by rules ("filters") only show the photos that were added by hand.
 */
class PhotosAlbumService {
    private const ALBUMS = 'photos_albums';
    private const FILES = 'photos_albums_files';
    private const COLLABS = 'photos_albums_collabs';
    private const TYPE_USER = 0;
    private const TYPE_GROUP = 1;
    private const TYPE_LINK = 3;

    private ?bool $available = null;

    public function __construct(
        private IDBConnection $db,
        private IAppManager $appManager,
        private IGroupManager $groupManager,
        private IUserManager $userManager,
        private LibraryService $library,
    ) {
    }

    public function available(): bool {
        if ($this->available === null) {
            try {
                $this->available = $this->appManager->isInstalled('photos')
                    && $this->db->tableExists(self::ALBUMS) && $this->db->tableExists(self::FILES);
            } catch (\Throwable $e) {
                $this->available = false;
            }
        }
        return $this->available;
    }

    private function collabsAvailable(): bool {
        try {
            return $this->db->tableExists(self::COLLABS);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------- reading

    public function find(int $id): ?array {
        if (!$this->available()) {
            return null;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('album_id', 'name', 'user', 'created', 'last_added_photo')->from(self::ALBUMS)
            ->where($qb->expr()->eq('album_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $qb->executeQuery()->fetch();
        return $row === false ? null : $row;
    }

    /** The album if the user owns it or it's shared with them (or a group of theirs). @throws FeedException */
    public function readable(string $userId, int $id): array {
        $album = $this->find($id);
        if ($album !== null && ($album['user'] === $userId || in_array($id, $this->sharedIds($userId), true))) {
            return $album;
        }
        throw new FeedException('Album not found', Http::STATUS_NOT_FOUND);
    }

    /** Ids of Photos albums shared with this user directly or through their groups. */
    private function sharedIds(string $userId): array {
        if (!$this->available() || !$this->collabsAvailable()) {
            return [];
        }
        $user = $this->userManager->get($userId);
        $groups = $user === null ? [] : $this->groupManager->getUserGroupIds($user);
        $qb = $this->db->getQueryBuilder();
        $or = [$qb->expr()->andX(
            $qb->expr()->eq('collaborator_type', $qb->createNamedParameter(self::TYPE_USER, IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('collaborator_id', $qb->createNamedParameter($userId)),
        )];
        if ($groups !== []) {
            $or[] = $qb->expr()->andX(
                $qb->expr()->eq('collaborator_type', $qb->createNamedParameter(self::TYPE_GROUP, IQueryBuilder::PARAM_INT)),
                $qb->expr()->in('collaborator_id', $qb->createNamedParameter($groups, IQueryBuilder::PARAM_STR_ARRAY)),
            );
        }
        $qb->selectDistinct('album_id')->from(self::COLLABS)->where($qb->expr()->orX(...$or));
        $out = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $out[] = (int)$id;
        }
        $result->closeCursor();
        return $out;
    }

    /** ['own' => [...], 'shared' => [...]] summaries. */
    public function listFor(string $userId): array {
        if (!$this->available()) {
            return ['own' => [], 'shared' => []];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('album_id', 'name', 'user', 'created', 'last_added_photo')->from(self::ALBUMS)
            ->where($qb->expr()->eq('user', $qb->createNamedParameter($userId)));
        $own = $qb->executeQuery()->fetchAll();
        $shared = [];
        $ids = array_diff($this->sharedIds($userId), array_map(static fn ($r) => (int)$r['album_id'], $own));
        foreach ($ids as $id) {
            $a = $this->find($id);
            if ($a !== null) {
                $shared[] = $a;
            }
        }
        $sort = static fn ($a, $b) => ($b['end'] ?? 0) <=> ($a['end'] ?? 0) ?: strnatcasecmp($a['name'], $b['name']);
        $ownOut = array_map(fn ($a) => $this->summary($a, $userId), $own);
        $sharedOut = array_map(fn ($a) => $this->summary($a, $userId), $shared);
        usort($ownOut, $sort);
        usort($sharedOut, $sort);
        return ['own' => $ownOut, 'shared' => $sharedOut];
    }

    /** [fileId => owner] for the album's photos. */
    public function files(int $albumId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('file_id', 'owner')->from(self::FILES)
            ->where($qb->expr()->eq('album_id', $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT)));
        $out = [];
        $result = $qb->executeQuery();
        while (($r = $result->fetch()) !== false) {
            $out[(int)$r['file_id']] = (string)($r['owner'] ?? '');
        }
        $result->closeCursor();
        return $out;
    }

    /**
     * Index entries of the album's photos, newest first. Each photo comes from its owner's own
     * folder (the person who added it); photos from shares or external storage aren't shown.
     */
    public function entries(array $album): array {
        $byOwner = [];
        foreach ($this->files((int)$album['album_id']) as $fid => $owner) {
            $byOwner[$owner === '' ? (string)$album['user'] : $owner][] = $fid;
        }
        $all = [];
        foreach ($byOwner as $owner => $ids) {
            if (!$this->userManager->userExists($owner)) {
                continue;
            }
            array_push($all, ...LibraryService::onlyIds($this->library->index($owner), $ids));
        }
        usort($all, static fn ($a, $b) => [$b[1], $b[0]] <=> [$a[1], $a[0]]);
        return $all;
    }

    /** Whose file it is, if it's in the album. */
    public function ownerOf(array $album, int $fileId): ?string {
        $files = $this->files((int)$album['album_id']);
        if (!isset($files[$fileId])) {
            return null;
        }
        return $files[$fileId] === '' ? (string)$album['user'] : $files[$fileId];
    }

    public function summary(array $album, string $viewer): array {
        $id = (int)$album['album_id'];
        $entries = $this->entries($album);
        $ids = array_map(static fn ($e) => $e[0], $entries);
        $cover = (int)$album['last_added_photo'];
        if ($cover <= 0 || !in_array($cover, $ids, true)) {
            $cover = $ids[0] ?? null;
        }
        $owner = (string)$album['user'];
        $collabs = $this->collaborators($id);
        return [
            'id' => 'p' . $id,
            'source' => 'photos',
            'name' => (string)$album['name'],
            'count' => count($entries),
            'cover' => $cover,
            'start' => $entries === [] ? null : end($entries)[1],
            'end' => $entries === [] ? null : $entries[0][1],
            // Changes whenever photos are added or removed (phones re-read the list only then).
            'version' => self::version($ids),
            'updated' => (int)$album['created'],
            'owner' => $owner,
            'ownerName' => $this->userManager->getDisplayName($owner) ?? $owner,
            'shares' => $viewer === $owner ? $collabs['people'] : null,
            'link' => $viewer === $owner ? $collabs['link'] : null,
            'collaborators' => $viewer === $owner ? $collabs['raw'] : null,
            // Everyone it's shared with (people and groups), for the avatars under its title.
            'members' => array_map(static fn ($p) => ['id' => $p['user'], 'type' => $p['type'] === self::TYPE_GROUP ? 'group' : 'user', 'name' => $p['name']], $collabs['people']),
        ];
    }

    /** Short stamp of an album's photo ids (any order). */
    public static function version(array $ids): string {
        sort($ids);
        return substr(md5(implode(',', $ids)), 0, 12);
    }

    private function collaborators(int $albumId): array {
        $people = [];
        $link = null;
        $raw = [];
        if (!$this->collabsAvailable()) {
            return ['people' => [], 'link' => null, 'raw' => []];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('collaborator_id', 'collaborator_type')->from(self::COLLABS)
            ->where($qb->expr()->eq('album_id', $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT)));
        foreach ($qb->executeQuery()->fetchAll() as $r) {
            $type = (int)$r['collaborator_type'];
            $cid = (string)$r['collaborator_id'];
            $raw[] = ['id' => $cid, 'type' => $type];
            if ($type === self::TYPE_USER) {
                $people[] = ['user' => $cid, 'type' => $type, 'name' => $this->userManager->getDisplayName($cid) ?? $cid];
            } elseif ($type === self::TYPE_GROUP) {
                $people[] = ['user' => $cid, 'type' => $type, 'name' => $this->groupManager->get($cid)?->getDisplayName() ?? $cid];
            } elseif ($type === self::TYPE_LINK) {
                $link = $cid;
            }
        }
        return ['people' => $people, 'link' => $link, 'raw' => $raw];
    }

    /** Album with this public link token (made in Photos or migrated from NextSync). */
    public function findByToken(string $token): ?array {
        if (!$this->available() || !$this->collabsAvailable() || !preg_match('/^[A-Za-z0-9]{16,64}$/', $token)) {
            return null;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('album_id')->from(self::COLLABS)
            ->where($qb->expr()->eq('collaborator_type', $qb->createNamedParameter(self::TYPE_LINK, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('collaborator_id', $qb->createNamedParameter($token)));
        $id = $qb->executeQuery()->fetchOne();
        return $id === false ? null : $this->find((int)$id);
    }

    /**
     * One-time move of NextSync's own albums into the Photos app (1.19.0-beta.3), so there is one
     * set of albums. Shares and public links (same token) move with them. @return int moved
     */
    public function importNextSyncAlbums(): int {
        if (!$this->available() || !$this->db->tableExists(AlbumService::ALBUMS)) {
            return 0;
        }
        $albums = $this->db->getQueryBuilder();
        $albums->select('*')->from(AlbumService::ALBUMS);
        $moved = 0;
        foreach ($albums->executeQuery()->fetchAll() as $a) {
            $this->db->beginTransaction();
            try {
                $name = $this->freeName((string)$a['user_id'], (string)$a['name']);
                $qb = $this->db->getQueryBuilder();
                $qb->insert(self::ALBUMS)->values([
                    'name' => $qb->createNamedParameter($name),
                    'user' => $qb->createNamedParameter((string)$a['user_id']),
                    'created' => $qb->createNamedParameter((int)$a['created_at'], IQueryBuilder::PARAM_INT),
                    'location' => $qb->createNamedParameter(''),
                    'last_added_photo' => $qb->createNamedParameter(-1, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
                $newId = $qb->getLastInsertId();
                $files = $this->db->getQueryBuilder();
                $files->select('fileid', 'added_at')->from(AlbumService::FILES)
                    ->where($files->expr()->eq('album_id', $files->createNamedParameter((int)$a['id'], IQueryBuilder::PARAM_INT)))
                    ->orderBy('added_at')->addOrderBy('fileid');
                $last = -1;
                foreach ($files->executeQuery()->fetchAll() as $f) {
                    $ins = $this->db->getQueryBuilder();
                    $ins->insert(self::FILES)->values([
                        'album_id' => $ins->createNamedParameter($newId, IQueryBuilder::PARAM_INT),
                        'file_id' => $ins->createNamedParameter((int)$f['fileid'], IQueryBuilder::PARAM_INT),
                        'added' => $ins->createNamedParameter((int)$f['added_at'], IQueryBuilder::PARAM_INT),
                        'owner' => $ins->createNamedParameter((string)$a['user_id']),
                    ])->executeStatement();
                    $last = (int)$f['fileid'];
                }
                // Photos shows the most recently added photo as the cover: keep the chosen cover.
                $cover = $a['cover'] !== null ? (int)$a['cover'] : $last;
                $up = $this->db->getQueryBuilder();
                $up->update(self::ALBUMS)->set('last_added_photo', $up->createNamedParameter($cover, IQueryBuilder::PARAM_INT))
                    ->where($up->expr()->eq('album_id', $up->createNamedParameter($newId, IQueryBuilder::PARAM_INT)))->executeStatement();
                if ($this->collabsAvailable()) {
                    $shares = $this->db->getQueryBuilder();
                    $shares->select('user_id')->from(AlbumService::SHARES)
                        ->where($shares->expr()->eq('album_id', $shares->createNamedParameter((int)$a['id'], IQueryBuilder::PARAM_INT)));
                    foreach ($shares->executeQuery()->fetchAll() as $sh) {
                        $this->addCollab($newId, (string)$sh['user_id'], self::TYPE_USER);
                    }
                    if (($a['link_token'] ?? '') !== '' && $a['link_token'] !== null) {
                        $this->addCollab($newId, (string)$a['link_token'], self::TYPE_LINK);
                    }
                }
                foreach ([AlbumService::FILES, AlbumService::SHARES] as $t) {
                    $del = $this->db->getQueryBuilder();
                    $del->delete($t)->where($del->expr()->eq('album_id', $del->createNamedParameter((int)$a['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
                }
                $del = $this->db->getQueryBuilder();
                $del->delete(AlbumService::ALBUMS)->where($del->expr()->eq('id', $del->createNamedParameter((int)$a['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
                $this->db->commit();
                $moved++;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }
        return $moved;
    }

    /**
     * Makes a Photos album for a smart album (1.22.0). Written straight into the Photos app's
     * tables, like importNextSyncAlbums(), because the server fills it with no browser around.
     * @throws FeedException 409 when the user already has an album with this name
     */
    public function createAlbum(string $user, string $name): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('album_id')->from(self::ALBUMS)
            ->where($qb->expr()->eq('user', $qb->createNamedParameter($user)))
            ->andWhere($qb->expr()->eq('name', $qb->createNamedParameter($name)));
        if ($qb->executeQuery()->fetchOne() !== false) {
            throw new FeedException('An album with this name already exists', Http::STATUS_CONFLICT);
        }
        $ins = $this->db->getQueryBuilder();
        $ins->insert(self::ALBUMS)->values([
            'name' => $ins->createNamedParameter($name),
            'user' => $ins->createNamedParameter($user),
            'created' => $ins->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            'location' => $ins->createNamedParameter(''),
            'last_added_photo' => $ins->createNamedParameter(-1, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        return $ins->getLastInsertId();
    }

    /** Adds the owner's files to a Photos album (ones already in it are skipped). @return int added */
    public function addFiles(int $albumId, string $owner, array $fileIds): int {
        $have = $this->files($albumId);
        $now = time();
        $added = 0;
        $last = null;
        foreach ($fileIds as $fid) {
            $fid = (int)$fid;
            if (isset($have[$fid])) {
                continue;
            }
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::FILES)->values([
                'album_id' => $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT),
                'file_id' => $qb->createNamedParameter($fid, IQueryBuilder::PARAM_INT),
                'added' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'owner' => $qb->createNamedParameter($owner),
            ])->executeStatement();
            $have[$fid] = $owner;
            $last = $fid;
            $added++;
        }
        if ($last !== null) {
            $up = $this->db->getQueryBuilder();
            $up->update(self::ALBUMS)->set('last_added_photo', $up->createNamedParameter($last, IQueryBuilder::PARAM_INT))
                ->where($up->expr()->eq('album_id', $up->createNamedParameter($albumId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
        return $added;
    }

    private function addCollab(int $albumId, string $id, int $type): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::COLLABS)->values([
            'album_id' => $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT),
            'collaborator_id' => $qb->createNamedParameter($id),
            'collaborator_type' => $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    /** Photos needs album names to be unique per user. */
    private function freeName(string $user, string $name): string {
        $candidate = $name;
        for ($i = 2; $i < 100; $i++) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('album_id')->from(self::ALBUMS)
                ->where($qb->expr()->eq('user', $qb->createNamedParameter($user)))
                ->andWhere($qb->expr()->eq('name', $qb->createNamedParameter($candidate)));
            if ($qb->executeQuery()->fetchOne() === false) {
                return $candidate;
            }
            $candidate = $name . ' (' . $i . ')';
        }
        return $name . ' (' . time() . ')';
    }
}
