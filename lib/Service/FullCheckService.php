<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;

/**
 * "Check everything" from the admin page: a full run (re-read every photo and video, correct any
 * wrong hash) done in batches. Its place is saved in app config, so it continues across admin-page
 * requests and background-job runs until every file has been checked. Stored hashes stay in use
 * the whole time; phones only get changes for files whose hash actually changed.
 */
class FullCheckService {
    private const KEY = 'full_check';

    public function __construct(
        private IAppConfig $config,
        private HashService $hashes,
        private ActivityService $activity,
    ) {
    }

    /** @return array{active:bool, after:int, done:int, total:int, corrected:int, started:int, finished:int} */
    public function state(): array {
        $s = json_decode($this->config->getValueString('nextsync', self::KEY, '', lazy: true), true);
        return (is_array($s) ? $s : []) + ['active' => false, 'stopped' => false, 'after' => 0, 'done' => 0, 'total' => 0, 'corrected' => 0, 'started' => 0, 'finished' => 0];
    }

    private function save(array $s): void {
        $this->config->setValueString('nextsync', self::KEY, (string)json_encode($s), lazy: true);
    }

    public function start(): array {
        $s = ['active' => true, 'stopped' => false, 'after' => 0, 'done' => 0, 'total' => $this->hashes->countForRun(HashService::MODE_FULL),
            'corrected' => 0, 'started' => time(), 'finished' => 0];
        $this->save($s);
        return $s;
    }

    public function stop(): void {
        $s = $this->state();
        if ($s['active']) {
            $s['active'] = false;
            $s['finished'] = time();
            $s['stopped'] = true;
            $this->save($s);
        }
    }

    /**
     * For `occ nextsync:full` (all users, no limit): continue the admin page's check if one is
     * running, else start one, so the page shows the occ run and ends up finished.
     */
    public function resumeOrStart(): array {
        $s = $this->state();
        return $s['active'] ? $s : $this->start();
    }

    /** Save progress made outside runFor() (the occ command). */
    public function update(array $s): void {
        $this->save($s);
    }

    /** Check files for up to $seconds; returns the new state. */
    public function runFor(int $seconds, string $source): array {
        $s = $this->state();
        if (!$s['active']) {
            return $s;
        }
        $start = time();
        $this->activity->start($source);
        try {
            while (time() - $start < $seconds) {
                $ids = $this->hashes->fileIdsForRun(HashService::MODE_FULL, null, (int)$s['after'], 100);
                if ($ids === []) {
                    $s['active'] = false;
                    $s['finished'] = time();
                    break;
                }
                foreach ($ids as $id) {
                    $before = $this->hashes->storedSha1($id);
                    $result = $this->hashes->hashFileId($id, true);
                    if ($before !== '' && $result === HashService::HASHED && $this->hashes->storedSha1($id) !== $before) {
                        $s['corrected']++;
                    }
                    $s['after'] = $id;
                    $s['done']++;
                    if (time() - $start >= $seconds) {
                        break 2;
                    }
                }
                $this->save($s); // keep our place after every batch
            }
        } finally {
            $this->save($s);
            $this->activity->finish();
        }
        return $s;
    }
}
