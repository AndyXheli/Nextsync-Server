<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;

/**
 * Remembers what the hasher is doing right now, what the last runs did, and when uploads were
 * last hashed, so the admin page and `occ nextsync:status` can show it.
 * Kept in app config; "now" writes are throttled to one every few seconds.
 */
class ActivityService {
    private const KEY_NOW = 'activity_now';
    private const KEY_LAST = 'activity_last';
    private const KEY_HISTORY = 'run_history';
    private const KEY_LAST_UPLOAD = 'last_upload_hashed';
    private const HISTORY_SIZE = 20;
    /** A run with no heartbeat for this long is treated as finished/crashed. */
    public const STALE_AFTER = 90;
    private const WRITE_EVERY = 3;

    private ?array $run = null;
    private int $lastWrite = 0;

    public function __construct(private IAppConfig $config) {
    }

    /** $source: 'background', 'admin', 'occ' or 'upload'. */
    public function start(string $source): void {
        $this->run = ['source' => $source, 'started' => time(), 'heartbeat' => time(), 'done' => 0, 'bytes' => 0, 'failed' => 0, 'current' => ''];
        $this->write(true);
    }

    public function tick(string $path, int $bytes, bool $ok): void {
        if ($this->run === null) {
            $this->start('upload');
        }
        $this->run['current'] = (string)preg_replace('#^/([^/]+)/files/#', '$1: ', $path);
        $this->run['heartbeat'] = time();
        if ($ok) {
            $this->run['done']++;
            $this->run['bytes'] += $bytes;
        } else {
            $this->run['failed']++;
        }
        $this->write(false);
    }

    public function finish(string $note = ''): void {
        if ($this->run === null) {
            return;
        }
        $r = $this->run;
        $this->run = null;
        // Blank it rather than delete it: deleting and re-creating the row while another process
        // (cron and an upload at once) writes it makes Nextcloud log "Value type is set to zero".
        $this->config->setValueString('nextsync', self::KEY_NOW, '', lazy: true);

        if ($r['source'] === 'upload') {
            // Single uploads would flood the history; just remember when the last one was hashed.
            if ($r['done'] > 0) {
                $this->config->setValueInt('nextsync', self::KEY_LAST_UPLOAD, time(), lazy: true);
            }
            return;
        }
        $entry = [
            'source' => $r['source'], 'started' => $r['started'], 'finished' => time(),
            'done' => $r['done'], 'bytes' => $r['bytes'], 'failed' => $r['failed'],
            'note' => $note !== '' ? $note : ($r['done'] + $r['failed'] === 0 ? 'Nothing to hash' : ''),
        ];
        $this->addHistory($entry);
        if ($r['done'] + $r['failed'] > 0) {
            $this->config->setValueString('nextsync', self::KEY_LAST, (string)json_encode($entry), lazy: true);
        }
    }

    /** Record a run that found nothing to do (so it's visible that the job did run). */
    public function recordIdle(string $source, string $note): void {
        $now = time();
        $this->addHistory(['source' => $source, 'started' => $now, 'finished' => $now,
            'done' => 0, 'bytes' => 0, 'failed' => 0, 'note' => $note]);
    }

    /** @return array{now: ?array, last: ?array, history: list<array>, lastUpload: int} */
    public function get(): array {
        $now = json_decode($this->config->getValueString('nextsync', self::KEY_NOW, '', lazy: true), true) ?: null;
        if ($now !== null && time() - (int)$now['heartbeat'] > self::STALE_AFTER) {
            $now = null;
        }
        return [
            'now' => $now,
            'last' => json_decode($this->config->getValueString('nextsync', self::KEY_LAST, '', lazy: true), true) ?: null,
            'history' => $this->history(),
            'lastUpload' => $this->config->getValueInt('nextsync', self::KEY_LAST_UPLOAD, 0, lazy: true),
        ];
    }

    /** @return list<array> newest first */
    public function history(): array {
        $h = json_decode($this->config->getValueString('nextsync', self::KEY_HISTORY, '', lazy: true), true);
        return is_array($h) ? array_values($h) : [];
    }

    private function addHistory(array $entry): void {
        $h = $this->history();
        array_unshift($h, $entry);
        $this->config->setValueString('nextsync', self::KEY_HISTORY,
            (string)json_encode(array_slice($h, 0, self::HISTORY_SIZE)), lazy: true);
    }

    private function write(bool $force): void {
        if (!$force && time() - $this->lastWrite < self::WRITE_EVERY) {
            return;
        }
        $this->lastWrite = time();
        $this->config->setValueString('nextsync', self::KEY_NOW, (string)json_encode($this->run), lazy: true);
    }
}
