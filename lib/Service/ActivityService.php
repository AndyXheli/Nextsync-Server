<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;

/**
 * Remembers what the hasher is doing right now (and what the last run did) so the admin
 * page can show it. Kept in app config; writes are throttled to one every few seconds.
 */
class ActivityService {
    private const KEY_NOW = 'activity_now';
    private const KEY_LAST = 'activity_last';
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

    public function finish(): void {
        if ($this->run === null) {
            return;
        }
        $r = $this->run;
        $this->run = null;
        $this->config->deleteKey('nextsync', self::KEY_NOW);
        if ($r['done'] + $r['failed'] === 0 || $r['source'] === 'upload') {
            return; // nothing to report / single uploads shouldn't hide the last real run
        }
        $this->config->setValueString('nextsync', self::KEY_LAST, json_encode([
            'source' => $r['source'], 'started' => $r['started'], 'finished' => time(),
            'done' => $r['done'], 'bytes' => $r['bytes'], 'failed' => $r['failed'],
        ]), lazy: true);
    }

    /** @return array{now: ?array, last: ?array} */
    public function get(): array {
        $now = json_decode($this->config->getValueString('nextsync', self::KEY_NOW, '', lazy: true), true) ?: null;
        if ($now !== null && time() - (int)$now['heartbeat'] > self::STALE_AFTER) {
            $now = null;
        }
        $last = json_decode($this->config->getValueString('nextsync', self::KEY_LAST, '', lazy: true), true) ?: null;
        return ['now' => $now, 'last' => $last];
    }

    private function write(bool $force): void {
        if (!$force && time() - $this->lastWrite < self::WRITE_EVERY) {
            return;
        }
        $this->lastWrite = time();
        $this->config->setValueString('nextsync', self::KEY_NOW, (string)json_encode($this->run), lazy: true);
    }
}
