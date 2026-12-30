<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;

/**
 * Keeps the offline place list (places.tsv + places-index.json) up to date.
 *
 * The app ships a list in data/. An updated list is written to the app's folder in Nextcloud's
 * data directory instead, so it survives app upgrades (which replace the app folder); whichever
 * of the two is newer is used.
 *
 * "Update place list" on the admin page downloads the public GeoNames list of towns with more
 * than 1,000 people (cities1000.zip, CC BY 4.0) and rebuilds the files in place, leaving out
 * parts of cities (neighborhoods) so photos are named after their town or city. This is the
 * only download the app ever makes, and nothing about anyone's photos is sent: it is a plain
 * download of a public file. Lookups themselves always stay on the server.
 */
class PlaceListService {
    public const SOURCE_URL = 'https://download.geonames.org/export/dump/cities1000.zip';
    /**
     * GeoNames feature codes left out: section of a city (neighborhood), historical, abandoned,
     * destroyed, historical capital. A photo is named after its town or city. Same as
     * scripts/build-places.py.
     */
    private const SKIP = ['PPLX' => true, 'PPLH' => true, 'PPLQ' => true, 'PPLW' => true, 'PPLCH' => true];
    /** A real list has ~170,000 places; anything far smaller is a broken download. */
    private const MIN_PLACES = 50000;

    private const FILES = ['places.tsv', 'places-index.json', 'places-meta.json'];

    /** Older than this, admins are told to update the list (or it updates itself if they chose that). */
    public const STALE_DAYS = 180;

    private string $bundled;
    private string $dir;
    private ?string $active = null;

    public function __construct(
        private IClientService $clients,
        private ITempManager $temp,
        IConfig $config,
        private ?IAppConfig $appConfig = null,
    ) {
        $this->bundled = dirname(__DIR__, 2) . '/data';
        $this->dir = rtrim($config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/')
            . '/appdata_' . $config->getSystemValueString('instanceid') . '/nextsync/places';
    }

    /** Folder holding the list in use: the downloaded one if it is newer than the one shipped. */
    public function activeDir(): string {
        if ($this->active === null) {
            $ok = is_file($this->dir . '/places-index.json') && is_file($this->dir . '/places.tsv');
            $this->active = $ok && self::meta($this->dir)['built'] >= self::meta($this->bundled)['built']
                ? $this->dir : $this->bundled;
        }
        return $this->active;
    }

    /** @return array{count:int, built:int, source:string, updated:bool} */
    /**
     * The list in use: count, built (Unix seconds), source, updated (downloaded on this server),
     * ageDays, stale (older than STALE_DAYS), auto (updates itself), autoError (last failed
     * automatic update, or '').
     */
    public function info(): array {
        $dir = $this->activeDir();
        $meta = self::meta($dir);
        $age = $meta['built'] > 0 ? intdiv(max(0, time() - (int)$meta['built']), 86400) : 0;
        return $meta + [
            'updated' => $dir === $this->dir,
            'ageDays' => $age,
            'stale' => $age > self::STALE_DAYS,
            'auto' => $this->autoUpdate(),
            'autoError' => (string)$this->appConfig?->getValueString('nextsync', 'places_auto_error', ''),
        ];
    }

    /** Whether the admin chose to let the list update itself when it gets old (off by default). */
    public function autoUpdate(): bool {
        return $this->appConfig?->getValueString('nextsync', 'places_auto_update', '0') === '1';
    }

    public function setAutoUpdate(bool $on): void {
        $this->appConfig?->setValueString('nextsync', 'places_auto_update', $on ? '1' : '0');
        if (!$on) {
            $this->appConfig?->deleteKey('nextsync', 'places_auto_error');
        }
    }

    /**
     * For the background job: update the list if the admin turned automatic updates on and it is
     * older than STALE_DAYS. A failure is kept for the admin page and Overview warning.
     * @return bool|null true updated, false failed, null nothing to do
     */
    public function updateIfStale(): ?bool {
        if (!$this->autoUpdate() || !$this->info()['stale']) {
            return null;
        }
        try {
            $this->update();
            $this->appConfig?->deleteKey('nextsync', 'places_auto_error');
            return true;
        } catch (\Throwable $e) {
            $this->appConfig?->setValueString('nextsync', 'places_auto_error', $e->getMessage());
            return false;
        }
    }

    private static function meta(string $dir): array {
        $meta = json_decode((string)@file_get_contents($dir . '/places-meta.json'), true);
        return (is_array($meta) ? $meta : []) + ['count' => 0, 'built' => 0, 'source' => ''];
    }

    /**
     * Download the latest list and rebuild the place files.
     * @return array{count:int, built:int, source:string, updated:bool}
     * @throws \RuntimeException with a message for the admin page
     */
    public function update(): array {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) || !is_writable($this->dir)) {
            throw new \RuntimeException('Cannot write to ' . $this->dir
                . '. Check that the web server user owns the Nextcloud data folder.');
        }
        @set_time_limit(600);
        $tmp = $this->temp->getTemporaryFile('.zip');
        if ($tmp === false) {
            throw new \RuntimeException('Could not create a temporary file.');
        }
        try {
            $this->clients->newClient()->get(self::SOURCE_URL, ['sink' => $tmp, 'timeout' => 300, 'connect_timeout' => 20]);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw new \RuntimeException('Download failed: ' . $e->getMessage());
        }
        try {
            $this->build($tmp);
            $this->appConfig?->deleteKey('nextsync', 'places_auto_error');
            return $this->info();
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Rebuild the place files from GeoNames cities1000 (the .zip as downloaded, or the unzipped
     * .txt). Same output as scripts/build-places.py.
     */
    public function build(string $file): array {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0750, true);
        }
        $zip = null;
        $in = false;
        if (str_starts_with((string)@file_get_contents($file, false, null, 0, 4), "PK\x03\x04")) {
            $zip = new \ZipArchive();
            if ($zip->open($file) === true) {
                $in = $zip->getStream('cities1000.txt');
            }
        } else {
            $in = @fopen($file, 'rb');
        }
        if ($in === false) {
            throw new \RuntimeException('Could not open the downloaded list.');
        }
        // One place per line, tab separated: 1 name, 4 latitude, 5 longitude, 7 feature code,
        // 8 country code, 14 population.
        $cells = [];
        $count = 0;
        while (($line = fgets($in)) !== false) {
            $c = explode("\t", rtrim($line, "\n"));
            if (count($c) < 9 || isset(self::SKIP[$c[7]]) || !is_numeric($c[4]) || !is_numeric($c[5])) {
                continue;
            }
            $name = trim(str_replace(["\t", "\r"], ' ', $c[1]));
            if ($name === '') {
                continue;
            }
            $lat = (float)$c[4];
            $lon = (float)$c[5];
            $key = (int)floor($lat) . ',' . (int)floor($lon);
            $cells[$key] = ($cells[$key] ?? '') . sprintf("%.4f\t%.4f\t%s\t%s\t%d\n", $lat, $lon, $name, $c[8], (int)($c[14] ?? 0));
            $count++;
        }
        fclose($in);
        $zip?->close();
        if ($count < self::MIN_PLACES) {
            throw new \RuntimeException("The downloaded list has only $count places; keeping the current list.");
        }

        // Write new files next to the old ones, then swap them in.
        ksort($cells, SORT_STRING);
        $tsv = $this->dir . '/places.tsv.new';
        $out = fopen($tsv, 'wb');
        $index = [];
        $offset = 0;
        foreach ($cells as $key => $blob) {
            fwrite($out, $blob);
            $index[$key] = [$offset, strlen($blob)];
            $offset += strlen($blob);
        }
        fclose($out);
        $meta = ['count' => $count, 'built' => time(), 'source' => self::SOURCE_URL];
        file_put_contents($this->dir . '/places-index.json.new', json_encode($index, JSON_UNESCAPED_SLASHES));
        file_put_contents($this->dir . '/places-meta.json.new', json_encode($meta, JSON_UNESCAPED_SLASHES));
        foreach (self::FILES as $f) {
            if (!rename($this->dir . '/' . $f . '.new', $this->dir . '/' . $f)) {
                throw new \RuntimeException('Could not replace ' . $f . ' in ' . $this->dir);
            }
        }
        $this->active = null;
        return $this->info();
    }
}
