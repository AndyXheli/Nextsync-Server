<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Location and date-taken statistics for the admin page, from NextSync's own reading of every
 * photo and video: how many have a location and a date, why the rest don't, top places (offline
 * GeoNames lookup), a coarse map grid and per-user coverage. One pass over our table, cached in
 * app config for CACHE_SECONDS.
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
        private PlaceFinder $places,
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
        // Everything is NextSync's own reading of the files.
        $gps = ['found' => 0, 'none' => 0];
        $date = ['found' => 0, 'none' => 0];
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
        $qb->select('h.fileid', 'h.user_id', 'h.exif_lat', 'h.exif_lon', 'h.exif_taken', 'h.exif_state', 'f.mtime', 'f.path', 'm.mimetype')
            ->selectAlias('s.id', 'storage_id')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->leftJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->neq('h.user_id', $qb->createNamedParameter('')));
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $isVideo = str_starts_with((string)$row['mimetype'], 'video/');
            $user = (string)$row['user_id'];
            $users[$user] ??= ['user' => $user, 'total' => 0, 'gps' => 0, 'date' => 0];
            $users[$user]['total']++;
            $byType[$isVideo ? 'videos' : 'images']['total']++;

            $lat = $lon = null;
            if ($row['exif_lat'] !== null && $row['exif_lon'] !== null) {
                [$lat, $lon] = [(float)$row['exif_lat'], (float)$row['exif_lon']];
                $gps['found']++;
            } else {
                $gps['none']++;
                $ext = strtolower(pathinfo((string)$row['path'], PATHINFO_EXTENSION)) ?: '(none)';
                $byExt[$ext] = ($byExt[$ext] ?? 0) + 1;
                if ((int)$row['exif_state'] === 0) {
                    $reason = 'notRead';       // location/date not read yet (background job will)
                } elseif ($isVideo) {
                    $reason = 'video';         // video read, but it has no GPS recorded
                } elseif ($row['exif_taken'] !== null) {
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

            $taken = $row['exif_taken'] === null ? null : (int)$row['exif_taken'];
            $date[$taken === null ? 'none' : 'found']++;
            if ($taken !== null) {
                $users[$user]['date']++;
                $y = (int)gmdate('Y', $taken);
                $years[$y] = ($years[$y] ?? 0) + 1;
            }

            $place = $lat === null ? null : $this->places->find($lat, $lon);
            if ($place !== null) {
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
