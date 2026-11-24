<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Location and date-taken statistics for the admin page: where each hashed photo/video's GPS and
 * date come from (Nextcloud's metadata, our EXIF read, or nowhere), top places, a coarse map
 * grid, and per-user coverage.
 *
 * Nextcloud keeps GPS inside a JSON blob per file, so this is one pass over the metadata; the
 * result is cached in app config for CACHE_SECONDS.
 */
class LocationStatsService {
    public const CACHE_SECONDS = 600;
    private const KEY = 'location_stats';
    /** Map cells are GRID degrees square. */
    private const GRID = 1.0;
    private const MAX_CELLS = 3000;

    public function __construct(
        private IDBConnection $db,
        private IAppConfig $config,
    ) {
    }

    public function get(bool $refresh = false): array {
        if (!$refresh) {
            $cached = json_decode($this->config->getValueString('nextsync', self::KEY, '', lazy: true), true);
            if (is_array($cached) && time() - (int)($cached['computedAt'] ?? 0) < self::CACHE_SECONDS) {
                return $cached;
            }
        }
        $stats = $this->compute();
        $this->config->setValueString('nextsync', self::KEY, (string)json_encode($stats), lazy: true);
        return $stats;
    }

    private function compute(): array {
        $gps = ['nextcloud' => 0, 'exif' => 0, 'none' => 0];
        $date = ['nextcloud' => 0, 'exif' => 0, 'fileTime' => 0, 'none' => 0];
        $byType = ['images' => ['total' => 0, 'gps' => 0], 'videos' => ['total' => 0, 'gps' => 0]];
        $places = [];
        $cells = [];
        $users = [];
        $years = [];
        // Why files have no location, so the number can be checked.
        $why = ['video' => 0, 'notRead' => 0, 'cameraNoGps' => 0, 'noExif' => 0];
        $byExt = [];
        $sample = [];
        $seen = 0;

        $qb = $this->db->getQueryBuilder();
        $qb->select('h.fileid', 'h.user_id', 'h.exif_lat', 'h.exif_lon', 'h.exif_taken', 'h.exif_state', 'f.mtime', 'f.path', 'm.mimetype', 'md.json')
            ->selectAlias('s.id', 'storage_id')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->leftJoin('h', 'files_metadata', 'md', $qb->expr()->eq('md.file_id', 'h.fileid'))
            ->leftJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->neq('h.user_id', $qb->createNamedParameter('')));
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $meta = [];
            if (is_string($row['json']) && $row['json'] !== '' && str_contains($row['json'], 'photos-')) {
                $meta = json_decode($row['json'], true) ?: [];
            }
            $isVideo = str_starts_with((string)$row['mimetype'], 'video/');
            $user = (string)$row['user_id'];
            $users[$user] ??= ['user' => $user, 'total' => 0, 'gps' => 0, 'date' => 0];
            $users[$user]['total']++;
            $byType[$isVideo ? 'videos' : 'images']['total']++;

            // GPS: Nextcloud first, then ours
            $lat = $lon = null;
            $g = $meta['photos-gps']['value'] ?? null;
            if (is_array($g) && is_numeric($g['latitude'] ?? null) && is_numeric($g['longitude'] ?? null)
                && !((float)$g['latitude'] == 0.0 && (float)$g['longitude'] == 0.0)) {
                [$lat, $lon] = [(float)$g['latitude'], (float)$g['longitude']];
                $gps['nextcloud']++;
            } elseif ($row['exif_lat'] !== null && $row['exif_lon'] !== null) {
                [$lat, $lon] = [(float)$row['exif_lat'], (float)$row['exif_lon']];
                $gps['exif']++;
            } else {
                $gps['none']++;
                $ext = strtolower(pathinfo((string)$row['path'], PATHINFO_EXTENSION)) ?: '(none)';
                $byExt[$ext] = ($byExt[$ext] ?? 0) + 1;
                if ($isVideo) {
                    $reason = 'video';         // GPS isn't read from videos (by Nextcloud or NextSync)
                } elseif ((int)$row['exif_state'] === 0) {
                    $reason = 'notRead';       // EXIF not read yet (background job will)
                } elseif ($row['exif_taken'] !== null || is_numeric($meta['photos-original_date_time']['value'] ?? null) && (int)$meta['photos-original_date_time']['value'] !== (int)$row['mtime']) {
                    $reason = 'cameraNoGps';   // has camera EXIF (a date taken) but no GPS: location was off
                } else {
                    $reason = 'noExif';        // no camera EXIF at all: screenshots, downloads, edited/exported images
                }
                $why[$reason]++;
                // Random sample to check by hand (reservoir sampling, 15 files).
                $seen++;
                $entry = ['fileId' => (int)$row['fileid'], 'user' => (string)$row['user_id'],
                    'path' => substr((string)$row['path'], 6), 'reason' => $reason,
                    'storage' => (string)($row['storage_id'] ?? ''), 'internal' => (string)$row['path']];
                if (count($sample) < 15) {
                    $sample[] = $entry;
                } elseif (($j = random_int(0, $seen - 1)) < 15) {
                    $sample[$j] = $entry;
                }
            }
            if ($lat !== null) {
                $users[$user]['gps']++;
                $byType[$isVideo ? 'videos' : 'images']['gps']++;
                $key = (floor($lat / self::GRID) * self::GRID + self::GRID / 2) . ',' . (floor($lon / self::GRID) * self::GRID + self::GRID / 2);
                $cells[$key] = ($cells[$key] ?? 0) + 1;
            }

            // Date taken: a real Nextcloud date, else ours, else only the file time
            $nc = $meta['photos-original_date_time']['value'] ?? null;
            $taken = null;
            if (is_numeric($nc) && (int)$nc !== (int)$row['mtime']) {
                $date['nextcloud']++;
                $taken = (int)$nc;
            } elseif ($row['exif_taken'] !== null) {
                $date['exif']++;
                $taken = (int)$row['exif_taken'];
            } elseif (is_numeric($nc)) {
                $date['fileTime']++;
            } else {
                $date['none']++;
            }
            if ($taken !== null) {
                $users[$user]['date']++;
                $y = (int)gmdate('Y', $taken);
                $years[$y] = ($years[$y] ?? 0) + 1;
            }

            $place = $meta['photos-place']['value'] ?? null;
            if (is_string($place) && $place !== '') {
                $places[$place] = ($places[$place] ?? 0) + 1;
            }
        }
        $result->closeCursor();

        arsort($places);
        arsort($cells);
        ksort($years);
        ksort($users);
        $grid = [];
        foreach (array_slice($cells, 0, self::MAX_CELLS, true) as $k => $n) {
            [$la, $lo] = array_map('floatval', explode(',', (string)$k));
            $grid[] = [$la, $lo, $n];
        }
        $topPlaces = [];
        foreach (array_slice($places, 0, 12, true) as $name => $n) {
            $topPlaces[] = ['name' => (string)$name, 'count' => $n];
        }
        $yearList = [];
        foreach ($years as $y => $n) {
            $yearList[] = ['year' => $y, 'count' => $n];
        }

        return [
            'computedAt' => time(),
            'total' => array_sum($gps),
            'gps' => $gps,
            'date' => $date,
            'byType' => $byType,
            'places' => $topPlaces,
            'placeCount' => count($places),
            'grid' => $grid,
            'gridSize' => self::GRID,
            'years' => $yearList,
            'users' => array_values($users),
            'noLocation' => ['why' => $why, 'byExt' => (function (array $e) { arsort($e); return array_slice($e, 0, 12, true); })($byExt), 'sample' => $sample],
        ];
    }
}
