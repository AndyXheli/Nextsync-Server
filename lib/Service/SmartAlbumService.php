<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Http;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Smart albums: a normal album (in the Photos app when it's installed, else NextSync's own) that
 * the server keeps filled with the user's photos taken at chosen places — whole countries or
 * towns. New photos are added by a background job; each photo is only ever added once, so one
 * the user takes out of the album stays out. Deleting the album ends the smart album.
 */
class SmartAlbumService {
    public const TABLE = 'nextsync_smart_albums';
    public const ADDED = 'nextsync_smart_added';
    private const MAX_PLACES = 50;

    public function __construct(
        private IDBConnection $db,
        private LibraryService $library,
        private AlbumService $own,
        private PhotosAlbumService $photos,
        private IUserManager $userManager,
        private LoggerInterface $logger,
    ) {
    }

    /** The user's smart albums: [{id, album, name, places, count}] (album: "p12" or "12"). */
    public function listFor(string $userId): array {
        $out = [];
        foreach ($this->rows('user_id', $userId) as $row) {
            $album = $this->album($row);
            if ($album === null) {
                $this->forget((int)$row['id']);      // the album was deleted
                continue;
            }
            $out[] = $this->summary($row, $album);
        }
        return $out;
    }

    /**
     * Makes the album, remembers its places and fills it.
     * @param array $places [{town?: string|null, country: "US"}]
     * @throws FeedException
     */
    public function create(string $userId, string $name, array $places): array {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 255) {
            throw new FeedException('Album name must be 1-255 characters', Http::STATUS_BAD_REQUEST);
        }
        $places = self::cleanPlaces($places);
        if ($places === []) {
            throw new FeedException('Pick at least one place', Http::STATUS_BAD_REQUEST);
        }
        if ($this->photos->available()) {
            $kind = 'photos';
            $albumId = $this->photos->createAlbum($userId, $name);
        } else {
            $kind = 'nextsync';
            $albumId = (int)$this->own->create($userId, $name)['id'];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::TABLE)->values([
            'user_id' => $qb->createNamedParameter($userId),
            'kind' => $qb->createNamedParameter($kind),
            'album_id' => $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT),
            'rules' => $qb->createNamedParameter(json_encode(['places' => $places], JSON_UNESCAPED_UNICODE)),
            'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        $row = $this->find($qb->getLastInsertId());
        if ($row === null) {
            throw new FeedException('Could not save the smart album', Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        $this->fill($row);
        $album = $this->album($row);
        return $album === null ? ['id' => (int)$row['id']] : $this->summary($row, $album);
    }

    /** Stops filling the album; the album and its photos stay. @throws FeedException */
    public function delete(string $userId, int $id): void {
        $row = $this->find($id);
        if ($row === null || $row['user_id'] !== $userId) {
            throw new FeedException('Smart album not found', Http::STATUS_NOT_FOUND);
        }
        $this->forget($id);
    }

    /** Background job: add new photos to every smart album. */
    public function fillAll(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::TABLE)->orderBy('filled_at');
        foreach ($qb->executeQuery()->fetchAll() as $row) {
            try {
                $this->fill($row);
            } catch (\Throwable $e) {
                $this->logger->warning('NextSync: filling smart album ' . $row['id'] . ' failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /** Adds the photos taken at the album's places that it hasn't had yet. @return int added */
    public function fill(array $row): int {
        $id = (int)$row['id'];
        $userId = (string)$row['user_id'];
        if (!$this->userManager->userExists($userId) || $this->album($row) === null) {
            $this->forget($id);
            return 0;
        }
        $had = array_flip($this->addedIds($id));
        $new = array_values(array_filter($this->matching($userId, self::placesOf($row)), static fn ($f) => !isset($had[$f])));
        if ($new !== []) {
            if ($row['kind'] === 'photos') {
                $this->photos->addFiles((int)$row['album_id'], $userId, $new);
            } else {
                $this->own->addFiles($userId, (int)$row['album_id'], $new);
            }
            foreach ($new as $fid) {
                $ins = $this->db->getQueryBuilder();
                $ins->insert(self::ADDED)->values([
                    'smart_id' => $ins->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                    'fileid' => $ins->createNamedParameter($fid, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            }
        }
        $up = $this->db->getQueryBuilder();
        $up->update(self::TABLE)->set('filled_at', $up->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($up->expr()->eq('id', $up->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        return count($new);
    }

    /** A user was deleted. */
    public function deleteUser(string $userId): void {
        foreach ($this->rows('user_id', $userId) as $row) {
            $this->forget((int)$row['id']);
        }
    }

    // ------------------------------------------------------------------- helpers

    /** The user's photos taken in any of these places (timeline only, not archived). */
    private function matching(string $userId, array $places): array {
        $countries = [];
        $towns = [];
        foreach ($places as $p) {
            if ($p['town'] === null) {
                $countries[$p['country']] = true;
            } else {
                $towns[$p['town'] . "\t" . $p['country']] = true;
            }
        }
        // Only what the timeline shows (a Live Photo's video goes with its photo, not on its own).
        $shown = [];
        foreach ($this->library->viewEntries($userId, 'timeline') as $e) {
            $shown[(int)$e[0]] = true;      // entry [fileId, taken, …]
        }
        $out = [];
        foreach ($this->library->placeMap($userId) as $fid => [$town, $cc]) {
            if ($cc !== '' && isset($shown[$fid]) && (isset($countries[$cc]) || isset($towns[$town . "\t" . $cc]))) {
                $out[] = (int)$fid;
            }
        }
        return $out;
    }

    /** [{town: string|null, country: "US"}], at most 50, no repeats. */
    private static function cleanPlaces(array $places): array {
        $out = [];
        foreach ($places as $p) {
            if (!is_array($p)) {
                continue;
            }
            $cc = strtoupper(trim((string)($p['country'] ?? '')));
            if (!preg_match('/^[A-Z]{2}$/', $cc)) {
                continue;
            }
            $town = isset($p['town']) && trim((string)$p['town']) !== '' ? mb_substr(trim((string)$p['town']), 0, 200) : null;
            $out[($town ?? '') . "\t" . $cc] = ['town' => $town, 'country' => $cc];
        }
        // A whole country covers its towns.
        foreach ($out as $k => $p) {
            if ($p['town'] !== null && isset($out["\t" . $p['country']])) {
                unset($out[$k]);
            }
        }
        return array_slice(array_values($out), 0, self::MAX_PLACES);
    }

    private static function placesOf(array $row): array {
        $rules = json_decode((string)$row['rules'], true);
        return is_array($rules) && is_array($rules['places'] ?? null) ? self::cleanPlaces($rules['places']) : [];
    }

    /** The album row, or null when it was deleted. */
    private function album(array $row): ?array {
        if ($row['kind'] === 'photos') {
            return $this->photos->available() ? $this->photos->find((int)$row['album_id']) : null;
        }
        return $this->own->find((int)$row['album_id']);
    }

    private function summary(array $row, array $album): array {
        $photos = $row['kind'] === 'photos';
        return [
            'id' => (int)$row['id'],
            'album' => ($photos ? 'p' : '') . (int)$row['album_id'],
            'name' => (string)$album['name'],
            'places' => self::placesOf($row),
            'added' => count($this->addedIds((int)$row['id'])),
            'filled' => (int)$row['filled_at'],
        ];
    }

    private function find(int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::TABLE)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $qb->executeQuery()->fetch();
        return $row === false ? null : $row;
    }

    private function rows(string $col, string $value): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::TABLE)->where($qb->expr()->eq($col, $qb->createNamedParameter($value)));
        return $qb->executeQuery()->fetchAll();
    }

    private function addedIds(int $id): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('fileid')->from(self::ADDED)->where($qb->expr()->eq('smart_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $out = [];
        $result = $qb->executeQuery();
        while (($f = $result->fetchOne()) !== false) {
            $out[] = (int)$f;
        }
        $result->closeCursor();
        return $out;
    }

    private function forget(int $id): void {
        foreach ([[self::ADDED, 'smart_id'], [self::TABLE, 'id']] as [$table, $col]) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->eq($col, $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }
}
