<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Smaller, streamable copies of videos for the phones: when a phone plays a
 * video, ffmpeg turns it into an HLS stream (H.264, at most 1080p, ~5 Mbit/s) that the phone can
 * start playing after the first few seconds are ready. The copies are kept and reused, and trimmed
 * to a size budget (oldest-watched first).
 *
 * A server without a fast processor or GPU converts a 4K video slower than it plays, so the first time it's
 * watched it keeps stopping. Optionally (admin page) VideoPrepareJob makes those copies ahead of time, see prepare().
 *
 * Experimental and off by default. Needs ffmpeg on the server. Turn on with
 * `occ config:app:set nextsync video_transcode --value=yes` (or on the admin page).
 * ffmpeg's path can be set with `occ config:system:set nextsync.ffmpeg --value=/path/to/ffmpeg`,
 * or on the admin page.
 */
class VideoTranscodeService {
    /** At most this many ffmpeg processes at once (a server is not a render farm). */
    private const MAX_RUNNING = 2;
    /** Default space for the copies; `occ config:app:set nextsync video_cache_gb --value=40`. */
    private const DEFAULT_BUDGET_GB = 20;
    private const SEGMENT = '/^s\d{5}\.ts$/';
    /** Goes up when copies come out differently; 2: right colours for HDR. Older copies of HDR videos are remade. */
    private const COPY_VERSION = 2;
    /** The folder a copy is made in ahead of time; moved to its own name when it's done. */
    private const PREPARING = 'prepare';
    /** How much of the space may be filled ahead of time; the rest is for what people actually watch. */
    private const PREPARE_SHARE = 0.8;

    private ?string $ffmpeg = null;
    private bool $ffmpegChecked = false;

    public function __construct(
        private IConfig $config,
        private IAppConfig $appConfig,
        private IRootFolder $rootFolder,
        private LoggerInterface $logger,
        private IDBConnection $db,
    ) {
    }

    public function enabled(): bool {
        return $this->appConfig->getValueString('nextsync', 'video_transcode', 'no') === 'yes';
    }

    public function budgetGb(): int {
        return max(1, (int)$this->appConfig->getValueString('nextsync', 'video_cache_gb', (string)self::DEFAULT_BUDGET_GB));
    }

    /** Admin page: turn conversion on/off and set the space for the copies. */
    public function configure(bool $enabled, int $budgetGb, ?bool $prepare = null): void {
        $this->appConfig->setValueString('nextsync', 'video_transcode', $enabled ? 'yes' : 'no');
        $this->appConfig->setValueString('nextsync', 'video_cache_gb', (string)max(1, min(10000, $budgetGb)));
        if ($prepare !== null) {
            $this->appConfig->setValueString('nextsync', 'video_prepare', $prepare ? 'yes' : 'no');
        }
        if (!$enabled || !$this->preparing()) {
            $this->stopPreparing();
        }
    }

    /** Whether 4K videos are made ready in the background (off unless an admin turns it on: it's a lot of work). */
    public function preparing(): bool {
        return $this->appConfig->getValueString('nextsync', 'video_prepare', 'no') === 'yes';
    }

    /** Admin page: ffmpeg's path ('' = find it automatically). @throws \InvalidArgumentException */
    public function setFfmpegPath(string $path): void {
        $path = trim($path);
        if ($path === '') {
            $this->config->deleteSystemValue('nextsync.ffmpeg');
        } elseif (!@is_file($path) || !@is_executable($path)) {
            throw new \InvalidArgumentException('No program at ' . $path);
        } else {
            $this->config->setSystemValue('nextsync.ffmpeg', $path);
        }
        $this->ffmpegChecked = false;
        $this->ffmpeg = null;
    }

    public function configuredPath(): string {
        return $this->config->getSystemValueString('nextsync.ffmpeg', '');
    }

    public function execAllowed(): bool {
        return function_exists('exec') && function_exists('proc_open');
    }

    /** First line of `ffmpeg -version`, e.g. "ffmpeg version 6.1.1". */
    public function ffmpegVersion(): ?string {
        $path = $this->ffmpegPath();
        if ($path === null || !function_exists('exec')) {
            return null;
        }
        $out = [];
        @exec(escapeshellarg($path) . ' -version 2>/dev/null', $out);
        if (!isset($out[0]) || !preg_match('/^ffmpeg version (\S+)/', $out[0], $m)) {
            return null;
        }
        return $m[1];
    }

    /** @return array{hdr:bool, fps:float} from ffmpeg's description of the file. HDR: PQ or HLG. */
    private function probe(string $ffmpeg, string $source): array {
        $out = [];
        @exec(escapeshellarg($ffmpeg) . ' -hide_banner -i ' . escapeshellarg($source) . ' 2>&1', $out);
        foreach ($out as $line) {
            if (str_contains($line, 'Video:')) {
                return [
                    'hdr' => str_contains($line, 'smpte2084') || str_contains($line, 'arib-std-b67'),
                    'fps' => preg_match('/([\d.]+) fps/', $line, $m) ? (float)$m[1] : 0.0,
                ];
            }
        }
        return ['hdr' => false, 'fps' => 0.0];
    }

    /** @var array<string,bool> */
    private array $filters = [];

    /** Whether this ffmpeg has all of these filters. */
    private function hasFilters(string $ffmpeg, array $names): bool {
        if ($this->filters === []) {
            $out = [];
            @exec(escapeshellarg($ffmpeg) . ' -hide_banner -filters 2>/dev/null', $out);
            foreach ($out as $line) {
                if (preg_match('/^\s*\S+\s+(\w+)\s/', $line, $m)) {
                    $this->filters[$m[1]] = true;
                }
            }
            $this->filters['_checked'] = true;
        }
        foreach ($names as $name) {
            if (!isset($this->filters[$name])) {
                return false;
            }
        }
        return true;
    }

    /** `-fpsmax 30` (ffmpeg 4.4+): at most 30 frames a second, never more than the original. */
    private function fpsCap(): array {
        $version = $this->ffmpegVersion() ?? '';
        if (preg_match('/^n?(\d+)\.(\d+)/', $version, $m) && ((int)$m[1] > 4 || ((int)$m[1] === 4 && (int)$m[2] >= 4))) {
            return ['-fpsmax', '30'];
        }
        return [];
    }

    /** Delete every stored copy that isn't being made right now. @return int copies deleted */
    public function clear(): int {
        $n = 0;
        foreach (glob($this->root() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!$this->running($dir)) {
                $this->remove($dir);
                $n++;
            }
        }
        return $n;
    }

    /** Whether the server can transcode (ffmpeg found, exec allowed, not turned off). */
    public function available(): bool {
        if (!$this->enabled()) {
            return false;
        }
        if (!function_exists('exec') || !function_exists('proc_open')) {
            return false;
        }
        return $this->ffmpegPath() !== null;
    }

    public function ffmpegPath(): ?string {
        if ($this->ffmpegChecked) {
            return $this->ffmpeg;
        }
        $this->ffmpegChecked = true;
        $candidates = array_filter([
            $this->config->getSystemValueString('nextsync.ffmpeg', ''),
            '/usr/bin/ffmpeg',
            '/usr/local/bin/ffmpeg',
            '/opt/homebrew/bin/ffmpeg',
            '/var/snap/nextcloud/current/bin/ffmpeg',
        ]);
        foreach ($candidates as $path) {
            if (@is_file($path) && @is_executable($path)) {
                return $this->ffmpeg = $path;
            }
        }
        if (function_exists('exec')) {
            $out = [];
            @exec('command -v ffmpeg 2>/dev/null', $out);
            $found = trim($out[0] ?? '');
            if ($found !== '' && @is_executable($found)) {
                return $this->ffmpeg = $found;
            }
        }
        return null;
    }

    /** The signed-in user's own video with this file id, or null. */
    public function userVideo(string $userId, int $fileId): ?File {
        try {
            $node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
        } catch (\Throwable) {
            return null;
        }
        if (!($node instanceof File) || !str_starts_with($node->getMimetype(), 'video/')) {
            return null;
        }
        return $node;
    }

    /**
     * The HLS playlist for a video, starting the transcode if needed. Waits up to $waitSeconds for
     * the first segments. Returns null when it couldn't be started (or failed).
     */
    public function playlist(File $file, int $waitSeconds = 12): ?string {
        $dir = $this->dirFor($file);
        $playlist = $dir . '/index.m3u8';
        // Made with the old colours: remade now, or in the background when that's on (this one plays until then).
        if (!$this->preparing() && $this->finished($dir) && $this->outdated($file, $dir)) {
            $this->remove($dir);
        }
        if (!$this->finished($dir) && !$this->running($dir)) {
            if (is_file($dir . '/failed')) {
                return null;
            }
            if (!$this->start($file, $dir)) {
                return null;
            }
        }
        $deadline = microtime(true) + $waitSeconds;
        while (microtime(true) < $deadline) {
            $text = @file_get_contents($playlist);
            // Ready once two segments are listed (or the whole thing is done).
            if ($text !== false && (substr_count($text, '#EXTINF') >= 2 || str_contains($text, '#EXT-X-ENDLIST'))) {
                @touch($dir . '/used');
                @unlink($dir . '/prepared');
                return $text;
            }
            if (!$this->running($dir)) {
                $text = @file_get_contents($playlist);
                if ($text !== false && str_contains($text, '#EXT-X-ENDLIST')) {
                    @touch($dir . '/used');
                    return $text;
                }
                @touch($dir . '/failed');
                $this->logger->warning('NextSync: transcoding failed for file ' . $file->getId()
                    . ': ' . trim((string)@file_get_contents($dir . '/ffmpeg.log', false, null, 0, 4000)));
                return null;
            }
            usleep(250000);
        }
        return null;
    }

    /** A segment file of a video's stream, or null. */
    public function segmentPath(File $file, string $name): ?string {
        if (!preg_match(self::SEGMENT, $name)) {
            return null;
        }
        $path = $this->dirFor($file) . '/' . $name;
        return is_file($path) ? $path : null;
    }

    /** Deletes the oldest-watched copies until they fit the budget. Called by the daily job. */
    public function trim(): void {
        $root = $this->root();
        if (!is_dir($root)) {
            return;
        }
        $budget = $this->budgetGb() * 1024 * 1024 * 1024;
        $dirs = [];
        $total = 0;
        foreach ($this->copyDirs() as $dir) {
            if ($this->running($dir)) {
                continue;
            }
            $size = 0;
            foreach (glob($dir . '/*') ?: [] as $f) {
                $size += (int)@filesize($f);
            }
            $used = (int)(@filemtime($dir . '/used') ?: @filemtime($dir));
            // Failed attempts are retried after a day (ffmpeg may have been fixed/updated).
            if (is_file($dir . '/failed') && time() - (int)@filemtime($dir . '/failed') > 86400) {
                $this->remove($dir);
                continue;
            }
            $dirs[] = ['dir' => $dir, 'size' => $size, 'used' => $used];
            $total += $size;
        }
        usort($dirs, fn ($a, $b) => $a['used'] <=> $b['used']);
        foreach ($dirs as $d) {
            if ($total <= $budget) {
                break;
            }
            $this->remove($d['dir']);
            $total -= $d['size'];
        }
    }

    /** @return array{available:bool, ffmpeg:?string, copies:int, bytes:int} for occ / admin. */
    public function stats(): array {
        $copies = 0;
        $bytes = 0;
        foreach ($this->copyDirs() as $dir) {
            $copies++;
            foreach (glob($dir . '/*') ?: [] as $f) {
                $bytes += (int)@filesize($f);
            }
        }
        return [
            'available' => $this->available(), 'enabled' => $this->enabled(), 'ffmpeg' => $this->ffmpegPath(),
            'version' => $this->ffmpegVersion(), 'exec' => $this->execAllowed(), 'copies' => $copies, 'bytes' => $bytes,
            'budgetGb' => $this->budgetGb(), 'running' => $this->runningCount(),
            'prepare' => $this->preparing(), 'preparing' => $this->running($this->root() . '/' . self::PREPARING), 'path' => $this->configuredPath(),
        ];
    }

    // MARK: - Ahead of time

    /**
     * Makes copies of 4K videos before anyone plays them, the newest first and one at a time, for up to $seconds
     * (0: starts one and leaves). It stands still while a video someone is watching is converted.
     */
    public function prepare(int $seconds, bool $always = false): void {
        if ((!$always && !$this->preparing()) || !$this->available()) {
            if (!$always) {
                $this->stopPreparing();
            }
            return;
        }
        // One at a time: the background job and `occ nextsync:videos` (or two of them) share the work.
        @mkdir($this->root(), 0770, true);
        $lock = @fopen($this->root() . '/prepare.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            $this->prepareFor($seconds);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** How many copies are made (and current). For `occ nextsync:videos`. */
    public function copyCount(): int {
        return count(array_filter($this->copyDirs(), fn (string $d) => $this->finished($d)));
    }

    /** Whether another process holds the lock (`occ nextsync:videos` says so instead of waiting). */
    public function preparingElsewhere(): bool {
        $lock = @fopen($this->root() . '/prepare.lock', 'c');
        if ($lock === false) {
            return false;
        }
        $busy = !flock($lock, LOCK_EX | LOCK_NB);
        if (!$busy) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);
        return $busy;
    }

    private function prepareFor(int $seconds): void {
        $until = time() + $seconds;
        $dir = $this->root() . '/' . self::PREPARING;
        while (true) {
            if ($this->running($dir)) {
                $this->signal($this->runningCount() === 0);
                if (time() >= $until) {
                    return;
                }
                sleep(2);
                continue;
            }
            if (is_dir($dir) && !$this->putInPlace($dir)) {
                return;
            }
            if ($this->runningCount() > 0) {
                // Someone is watching a video being converted: wait for it, then go on.
                if (time() >= $until) {
                    return;
                }
                sleep(5);
                continue;
            }
            if (!$this->prepareNext($dir)) {
                return;
            }
        }
    }

    /** Lets the conversion made ahead of time go on, or makes it stand still. */
    private function signal(bool $go): void {
        $dir = $this->root() . '/' . self::PREPARING;
        if (PHP_OS_FAMILY !== 'Linux' || !$this->running($dir)) {
            return;
        }
        $pid = (int)@file_get_contents($dir . '/pid');
        if (function_exists('posix_kill')) {
            @posix_kill($pid, $go ? 18 : 19);       // SIGCONT, SIGSTOP
        } else {
            @exec('kill -' . ($go ? 'CONT' : 'STOP') . ' ' . $pid . ' 2>/dev/null');
        }
    }

    private function stopPreparing(): void {
        $dir = $this->root() . '/' . self::PREPARING;
        if (!is_dir($dir)) {
            return;
        }
        if ($this->running($dir)) {
            @exec('kill -KILL ' . (int)@file_get_contents($dir . '/pid') . ' 2>/dev/null');
            usleep(200000);
        }
        $this->remove($dir);
    }

    /** The conversion made ahead of time has ended: moves the copy to its own folder. False: not possible yet. */
    private function putInPlace(string $dir): bool {
        [$name, $taken] = explode(' ', (string)@file_get_contents($dir . '/target') . ' ') + ['', ''];
        if (preg_match('/^\d+-\d+$/', $name) !== 1) {
            $this->remove($dir);
            return true;
        }
        $to = $this->root() . '/' . $name;
        if (!$this->finished($dir)) {
            // Not tried again until the daily clean-up removes the mark.
            $this->logger->warning('NextSync: could not make video ' . $name . ' ready: '
                . trim((string)@file_get_contents($dir . '/ffmpeg.log', false, null, 0, 4000)));
            $this->remove($dir);
            @mkdir($to, 0770, true);
            @touch($to . '/failed');
            return true;
        }
        if ($this->running($to) || ($this->finished($to) && (int)@file_get_contents($to . '/version') >= self::COPY_VERSION)) {
            $this->remove($dir);       // someone played it meanwhile, which made one too
            return true;
        }
        if ($this->finished($to) && time() - (int)@filemtime($to . '/used') < 3600) {
            return false;              // the old one may still be playing
        }
        if (is_dir($to)) {
            $this->remove($to);
        }
        foreach (['pid', 'target', 'ffmpeg.log'] as $f) {
            @unlink($dir . '/' . $f);
        }
        @touch($dir . '/prepared');
        // Never watched: the first to go when space runs out, the oldest videos before newer ones.
        @touch($dir . '/used', min(time(), max(1, (int)$taken)));
        if (!@rename($dir, $to)) {
            $this->remove($dir);
        }
        return true;
    }

    /** Starts on the newest 4K video without a (current) copy. False when there's none, or no space for it. */
    private function prepareNext(string $dir): bool {
        $budget = $this->budgetGb() * 1024 * 1024 * 1024;
        $sizes = [];
        foreach ($this->copyDirs() as $d) {
            $sizes[basename($d)] = array_sum(array_map(fn (string $f) => (int)@filesize($f), glob($d . '/*') ?: []));
        }
        $total = array_sum($sizes);
        $planned = 0;
        $keep = [];
        foreach ($this->largeVideos() as $v) {
            $name = $v['id'] . '-' . $v['mtime'];
            $to = $this->root() . '/' . $name;
            $keep[$name] = true;
            $made = $this->finished($to);
            if ($made) {
                $planned += $sizes[$name] ?? 0;
                if ((int)@file_get_contents($to . '/version') >= self::COPY_VERSION) {
                    continue;
                }
            }
            if (is_file($to . '/failed') || $this->running($to)) {
                continue;
            }
            $need = $made ? 0 : (int)max(20_000_000, $v['size'] / 6);
            if ($planned + $need > $budget * self::PREPARE_SHARE) {
                return false;
            }
            // Room is made only from older videos nobody has watched, never from what people play.
            if ($total + $need > $budget) {
                foreach ($this->unwatched($v['taken']) as $old) {
                    if ($total + $need <= $budget) {
                        break;
                    }
                    if (!isset($keep[basename($old)])) {
                        $this->remove($old);
                        $total -= $sizes[basename($old)] ?? 0;
                    }
                }
                if ($total + $need > $budget) {
                    return false;
                }
            }
            $file = $this->userVideo($v['user'], $v['id']);
            if ($file === null || ($made && !$this->outdated($file, $to))) {
                continue;
            }
            if ($this->start($file, $dir, true)) {
                file_put_contents($dir . '/target', $name . ' ' . $v['taken']);
                return true;
            }
            if (is_dir($dir)) {
                $this->remove($dir);
            }
            @mkdir($to, 0770, true);
            @touch($to . '/failed');
        }
        return false;
    }

    /** @return string[] copies made ahead of time that were never watched, of videos older than $taken, oldest first */
    private function unwatched(int $taken): array {
        $found = [];
        foreach ($this->copyDirs() as $d) {
            $used = (int)@filemtime($d . '/used');
            if (is_file($d . '/prepared') && $used < $taken) {
                $found[$d] = $used;
            }
        }
        asort($found);
        return array_keys($found);
    }

    /** @return list<array{id:int, user:string, mtime:int, size:int, taken:int}> videos over 1080p, newest first */
    private function largeVideos(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'h.user_id', 'h.exif_taken', 'f.mtime', 'f.size')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->like('m.mimetype', $qb->createNamedParameter('video/%')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->gt('h.width', $qb->createNamedParameter(1920, IQueryBuilder::PARAM_INT)),
                $qb->expr()->gt('h.height', $qb->createNamedParameter(1920, IQueryBuilder::PARAM_INT)),
            ))
            ->andWhere($qb->expr()->notLike('f.path', $qb->createNamedParameter('files\_trashbin/%')))
            ->andWhere($qb->expr()->notLike('f.path', $qb->createNamedParameter('files\_versions/%')));
        $result = $qb->executeQuery();
        $videos = [];
        while ($row = $result->fetch()) {
            if ((string)$row['user_id'] !== '') {
                $videos[] = [
                    'id' => (int)$row['fileid'], 'user' => (string)$row['user_id'], 'mtime' => (int)$row['mtime'],
                    'size' => (int)$row['size'], 'taken' => (int)($row['exif_taken'] ?: $row['mtime']),
                ];
            }
        }
        $result->closeCursor();
        usort($videos, fn (array $a, array $b) => $b['taken'] <=> $a['taken']);
        return $videos;
    }

    // MARK: - Internals

    private function root(): string {
        return rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/')
            . '/appdata_' . $this->config->getSystemValueString('instanceid') . '/nextsync/video';
    }

    /** One folder per file version (id + modification time), so an edited video gets a new copy. */
    private function dirFor(File $file): string {
        return $this->root() . '/' . $file->getId() . '-' . $file->getMTime();
    }

    private function finished(string $dir): bool {
        $text = @file_get_contents($dir . '/index.m3u8');
        return $text !== false && str_contains($text, '#EXT-X-ENDLIST');
    }

    private function running(string $dir): bool {
        $pid = (int)@file_get_contents($dir . '/pid');
        if ($pid <= 0) {
            return false;
        }
        // After a restart another program can have the number: then it isn't ours, and mustn't be stopped either.
        $command = @file_get_contents('/proc/' . $pid . '/cmdline');
        if (is_string($command)) {
            // Empty: it has ended, but nothing has cleaned it up yet (usual in containers).
            return str_contains($command, $dir . '/');
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        return is_dir('/proc/' . $pid);
    }

    /** @return string[] the folders with a copy (made, being made or failed), without the one made ahead of time */
    private function copyDirs(): array {
        return array_values(array_filter(
            glob($this->root() . '/*', GLOB_ONLYDIR) ?: [],
            fn (string $d) => preg_match('/^\d+-\d+$/', basename($d)) === 1,
        ));
    }

    /** Conversions someone is waiting for. */
    private function runningCount(): int {
        return count(array_filter($this->copyDirs(), fn (string $d) => $this->running($d)));
    }

    private function start(File $file, string $dir, bool $ahead = false): bool {
        $ffmpeg = $this->ffmpegPath();
        if ($ffmpeg === null || $this->runningCount() >= self::MAX_RUNNING) {
            return false;
        }
        if (!$ahead) {
            // Someone is waiting for this one: the one made ahead of time stands still until it's done.
            $this->signal(false);
        }
        try {
            // Local storage: the file itself. Other storage: a local temporary copy.
            $source = $file->getStorage()->getLocalFile($file->getInternalPath());
        } catch (\Throwable $e) {
            $this->logger->warning('NextSync: no local copy for transcoding file ' . $file->getId() . ': ' . $e->getMessage());
            return false;
        }
        if (!is_string($source) || !is_file($source)) {
            return false;
        }
        if (is_dir($dir)) {
            $this->remove($dir);       // a stopped, unfinished attempt: start over
        }
        if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }
        $probe = $this->probe($ffmpeg, $source);
        // At most 1080p (either way round), H.264 + AAC, ~5 Mbit/s, 4-second HLS segments.
        $scale = "scale=w='min(1920,iw)':h='min(1920,ih)':force_original_aspect_ratio=decrease"
            . ':force_divisible_by=2';
        // Frames that won't be in the copy go first: shrinking and recolouring them too took a third longer.
        if ($probe['fps'] > 31) {
            $scale = 'fps=30,' . $scale;
        }
        // HDR originals (iPhone/Android HDR video): turn the colours into normal (SDR) ones, so the 8-bit
        // copy isn't labelled HDR. White is 203 nits, as phones record it, and stays nearly white; only what's brighter
        // is pressed together. Needs ffmpeg's zscale and tonemap filters; without them the copy is made as before.
        $colors = [];
        if ($probe['hdr'] && $this->hasFilters($ffmpeg, ['zscale', 'tonemap'])) {
            $scale .= ',zscale=t=linear:npl=203,format=gbrpf32le,zscale=p=bt709'
                . ',tonemap=tonemap=mobius:param=0.7:desat=0:peak=4.93,zscale=t=bt709:m=bt709:r=tv';
            $colors = ['-color_primaries', 'bt709', '-color_trc', 'bt709', '-colorspace', 'bt709'];
        }
        $scale .= ',format=yuv420p';
        // Fast enough for big phone videos (4K, 60/120 fps, HDR) to keep ahead of playback:
        // decode on the GPU when the server has one (falls back to the CPU by itself), and make
        // at most 30 frames a second (a 120 fps original would otherwise be 4x the work).
        $args = [
            $ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-hwaccel', 'auto',
            '-i', $source,
            '-map', '0:v:0', '-map', '0:a:0?',
            '-vf', $scale,
            ...$this->fpsCap(),
            ...$colors,
            '-c:v', 'libx264', '-preset', 'superfast', '-crf', '23', '-maxrate', '5M', '-bufsize', '10M',
            '-profile:v', 'high', '-g', '60', '-keyint_min', '60', '-sc_threshold', '0',
            '-c:a', 'aac', '-b:a', '128k', '-ac', '2',
            '-f', 'hls', '-hls_time', '4', '-hls_playlist_type', 'event', '-hls_list_size', '0',
            '-hls_segment_filename', $dir . '/s%05d.ts',
            $dir . '/index.m3u8',
        ];
        $cmd = 'nohup nice -n ' . ($ahead ? '19 ' : '10 ') . implode(' ', array_map('escapeshellarg', $args))
            . ' > ' . escapeshellarg($dir . '/ffmpeg.log') . ' 2>&1 & echo $!';
        $out = [];
        @exec($cmd, $out);
        $pid = (int)trim($out[0] ?? '');
        if ($pid <= 0) {
            @file_put_contents($dir . '/failed', 'could not start ffmpeg');
            return false;
        }
        file_put_contents($dir . '/pid', (string)$pid);
        file_put_contents($dir . '/version', (string)self::COPY_VERSION);
        @touch($dir . '/used');
        return true;
    }

    /** A finished copy that would come out differently now. Looks into the original once, then remembers. */
    private function outdated(File $file, string $dir): bool {
        if ((int)@file_get_contents($dir . '/version') >= self::COPY_VERSION) {
            return false;
        }
        $ffmpeg = $this->ffmpegPath();
        try {
            $source = $file->getStorage()->getLocalFile($file->getInternalPath());
        } catch (\Throwable) {
            return false;
        }
        if ($ffmpeg === null || !is_string($source) || !is_file($source)) {
            return false;
        }
        if ($this->probe($ffmpeg, $source)['hdr'] && $this->hasFilters($ffmpeg, ['zscale', 'tonemap'])) {
            return true;
        }
        @file_put_contents($dir . '/version', (string)self::COPY_VERSION);
        return false;
    }

    private function remove(string $dir): void {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
