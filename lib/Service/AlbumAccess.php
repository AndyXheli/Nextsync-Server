<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Http;

/**
 * One way to reach an album, wherever it lives:
 *  - Photos app albums (id "p<number>"): the normal case. NextSync reads them; changes go through
 *    the Photos app's WebDAV API from the browser.
 *  - NextSync's own albums (plain number): only on servers without the Photos app.
 * A reference is ['kind' => 'photos'|'nextsync', 'row' => the album's row].
 */
class AlbumAccess {
    public function __construct(
        private AlbumService $own,
        private PhotosAlbumService $photos,
        private LivePhotoService $livePhotos,
    ) {
    }

    public function photosAvailable(): bool {
        return $this->photos->available();
    }

    /** @throws FeedException 404 when it doesn't exist or isn't shared with the user */
    public function readable(string $userId, string $id): array {
        if (preg_match('/^p(\d+)$/', $id, $m)) {
            return ['kind' => 'photos', 'row' => $this->photos->readable($userId, (int)$m[1])];
        }
        if (ctype_digit($id)) {
            return ['kind' => 'nextsync', 'row' => $this->own->readable($userId, (int)$id)];
        }
        throw new FeedException('Album not found', Http::STATUS_NOT_FOUND);
    }

    public function byToken(string $token): ?array {
        $row = $this->photos->findByToken($token);
        if ($row !== null) {
            return ['kind' => 'photos', 'row' => $row];
        }
        $row = $this->own->findByToken($token);
        return $row === null ? null : ['kind' => 'nextsync', 'row' => $row];
    }

    public function entries(array $ref): array {
        return $ref['kind'] === 'photos' ? $this->photos->entries($ref['row']) : $this->own->entries($ref['row']);
    }

    public function summary(array $ref, ?string $viewer, bool $public = false): array {
        if ($ref['kind'] === 'nextsync') {
            return $this->own->summary($ref['row'], $viewer, $public) + ['source' => 'nextsync'];
        }
        $s = $this->photos->summary($ref['row'], (string)$viewer);
        if ($public) {
            unset($s['owner'], $s['ownerName'], $s['shares'], $s['link'], $s['collaborators']);
        }
        return $s;
    }

    /** Who owns this file, if it's in the album (a Live Photo's video goes with its photo). */
    public function fileOwner(array $ref, int $fileId): ?string {
        $owner = $this->ownerOf($ref, $fileId);
        if ($owner !== null) {
            return $owner;
        }
        foreach ($this->livePhotos->partnersOf([$fileId]) as $partner) {
            $owner = $this->ownerOf($ref, (int)$partner);
            if ($owner !== null) {
                return $owner;
            }
        }
        return null;
    }

    private function ownerOf(array $ref, int $fileId): ?string {
        if ($ref['kind'] === 'photos') {
            return $this->photos->ownerOf($ref['row'], $fileId);
        }
        return $this->own->contains($ref['row'], $fileId) ? (string)$ref['row']['user_id'] : null;
    }

    /** All albums the user can see: Photos albums, plus NextSync's own (none once moved to Photos). */
    /**
     * Photo ids of several albums at once, newest first: ['p12' => ['version' => …, 'ids' => […]]].
     * Albums the user can't see are left out.
     */
    public function items(string $userId, array $ids): array {
        $out = [];
        foreach ($ids as $id) {
            try {
                $ref = $this->readable($userId, (string)$id);
            } catch (FeedException $e) {
                continue;
            }
            $fileIds = array_map(static fn ($e) => $e[0], $this->entries($ref));
            $out[(string)$id] = ['version' => PhotosAlbumService::version($fileIds), 'ids' => $fileIds];
        }
        return $out;
    }

    public function listFor(string $userId): array {
        $p = $this->photos->listFor($userId);
        $n = $this->own->listFor($userId);
        $tag = static fn ($a) => $a + ['source' => 'nextsync'];
        return [
            'own' => array_merge($p['own'], array_map($tag, $n['own'])),
            'shared' => array_merge($p['shared'], array_map($tag, $n['shared'])),
            'photos' => $this->photos->available(),
        ];
    }
}
