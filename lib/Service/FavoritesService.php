<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\ITagManager;
use OCP\ITags;

/**
 * Favorites are Nextcloud's own stars (the same as Files → Favorites and the phone apps' hearts),
 * so a star set anywhere shows everywhere.
 */
class FavoritesService {
    /** @var array<string, array<int, true>> */
    private array $memo = [];

    public function __construct(
        private ITagManager $tagManager,
    ) {
    }

    private function tags(string $userId): ?ITags {
        return $this->tagManager->load('files', [], false, $userId);
    }

    /** Starred file ids of the user, as a set. */
    public function ids(string $userId): array {
        if (!isset($this->memo[$userId])) {
            $ids = $this->tags($userId)?->getFavorites();
            $this->memo[$userId] = is_array($ids) ? array_fill_keys(array_map('intval', $ids), true) : [];
        }
        return $this->memo[$userId];
    }

    /** Star or unstar these files (already checked to be the user's own). @return int how many changed */
    public function set(string $userId, array $fileIds, bool $on): int {
        $tags = $this->tags($userId);
        if ($tags === null) {
            return 0;
        }
        $have = $this->ids($userId);
        $n = 0;
        foreach ($fileIds as $id) {
            $id = (int)$id;
            if ($on === isset($have[$id])) {
                continue;
            }
            if ($on ? $tags->addToFavorites($id) : $tags->removeFromFavorites($id)) {
                $n++;
            }
        }
        unset($this->memo[$userId]);
        return $n;
    }
}
