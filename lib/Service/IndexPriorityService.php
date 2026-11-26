<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;

/**
 * Users whose phone is waiting on their first index (GET /api/v1/index with files pending).
 * Their files go to the front of the hash queue so a new user isn't stuck behind everyone
 * else's backfill. Oldest waiting user first; dropped once done or after a week.
 */
class IndexPriorityService {
    private const KEY = 'index_waiting';
    private const MAX_AGE = 7 * 86400;

    public function __construct(
        private IAppConfig $config,
    ) {
    }

    /** @return array<string,int> user => waiting since (unix seconds) */
    private function load(): array {
        $raw = json_decode($this->config->getValueString('nextsync', self::KEY, '{}'), true);
        return is_array($raw) ? array_map('intval', $raw) : [];
    }

    private function save(array $map): void {
        $this->config->setValueString('nextsync', self::KEY, json_encode((object)$map));
    }

    /** Mark a user as waiting (keeps their original place in line). */
    public function wait(string $userId): void {
        $map = $this->load();
        if (!isset($map[$userId])) {
            $map[$userId] = time();
            $this->save($map);
        }
    }

    public function done(string $userId): void {
        $map = $this->load();
        if (isset($map[$userId])) {
            unset($map[$userId]);
            $this->save($map);
        }
    }

    /** @return array<string,int> user => waiting since, oldest first */
    public function all(): array {
        $map = $this->load();
        $fresh = array_filter($map, fn (int $since) => $since > time() - self::MAX_AGE);
        if (count($fresh) !== count($map)) {
            $this->save($fresh);
        }
        asort($fresh);
        return $fresh;
    }

    /** @return string[] */
    public function waiting(): array {
        return array_map('strval', array_keys($this->all()));
    }
}
