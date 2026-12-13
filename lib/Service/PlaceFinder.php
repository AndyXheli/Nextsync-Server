<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

/**
 * Offline place names: the nearest town or city (population > 1000) to a GPS position.
 *
 * Data: GeoNames (https://www.geonames.org), licensed CC BY 4.0, built into data/places.tsv by
 * scripts/build-places.py. Rows are grouped by 1-degree map square and data/places-index.json
 * maps each square to its bytes, so a lookup only reads the squares around the point.
 */
class PlaceFinder {
    /** Further than this from any town: no place name (open sea, wilderness). */
    private const MAX_KM = 50.0;

    private ?array $index = null;
    /** @var array<string, list<array{0:float,1:float,2:string,3:string}>> */
    private array $cells = [];
    /** @var resource|null */
    private $file = null;
    /** Answers by position rounded to ~1 km: photos cluster, so most lookups repeat. */
    private array $memo = [];
    private string $dir;

    public function __construct(PlaceListService $list) {
        // The shipped list, or a newer one downloaded with "Update place list".
        $this->dir = $list->activeDir();
    }

    /** Name of the nearest town, or null. */
    public function find(?float $lat, ?float $lon): ?string {
        return $this->findPlace($lat, $lon)[0] ?? null;
    }

    /** Country of the nearest town (ISO 3166 two-letter code, e.g. "US"), or null. */
    public function country(?float $lat, ?float $lon): ?string {
        $code = $this->findPlace($lat, $lon)[1] ?? null;
        return $code === null || $code === '' ? null : $code;
    }

    /** @return array{0:string,1:string}|null the nearest town's name and country code */
    public function findPlace(?float $lat, ?float $lon): ?array {
        if ($lat === null || $lon === null || !$this->load()) {
            return null;
        }
        $key = round($lat, 2) . ',' . round($lon, 2);
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        if (count($this->memo) > 50000) {
            $this->memo = [];
        }
        return $this->memo[$key] = $this->nearest($lat, $lon);
    }

    /** @return array{0:string,1:string}|null */
    private function nearest(float $lat, float $lon): ?array {
        $best = null;
        $bestKm = self::MAX_KM;
        $cy = (int)floor($lat);
        $cx = (int)floor($lon);
        // The point's square and its neighbours (a square is at most ~111 km across).
        for ($dy = -1; $dy <= 1; $dy++) {
            for ($dx = -1; $dx <= 1; $dx++) {
                $x = $cx + $dx;
                $x = $x < -180 ? $x + 360 : ($x >= 180 ? $x - 360 : $x);
                foreach ($this->cell(($cy + $dy) . ',' . $x) as [$plat, $plon, $name, $country]) {
                    $km = self::km($lat, $lon, $plat, $plon);
                    if ($km < $bestKm) {
                        $bestKm = $km;
                        $best = [$name, $country];
                    }
                }
            }
        }
        return $best;
    }

    private function load(): bool {
        if ($this->index !== null) {
            return $this->index !== [];
        }
        $json = @file_get_contents($this->dir . '/places-index.json');
        $this->index = $json === false ? [] : (json_decode($json, true) ?: []);
        return $this->index !== [];
    }

    private function cell(string $key): array {
        if (isset($this->cells[$key])) {
            return $this->cells[$key];
        }
        $rows = [];
        if (isset($this->index[$key])) {
            if ($this->file === null) {
                $this->file = @fopen($this->dir . '/places.tsv', 'rb') ?: null;
            }
            if ($this->file !== null) {
                [$offset, $length] = $this->index[$key];
                fseek($this->file, (int)$offset);
                foreach (explode("\n", rtrim((string)fread($this->file, (int)$length), "\n")) as $line) {
                    $p = explode("\t", $line);
                    if (count($p) >= 3) {
                        $rows[] = [(float)$p[0], (float)$p[1], $p[2], strtoupper(trim($p[3] ?? ''))];
                    }
                }
            }
        }
        if (count($this->cells) > 2000) {
            $this->cells = []; // keep memory bounded on huge libraries
        }
        return $this->cells[$key] = $rows;
    }

    private static function km(float $lat1, float $lon1, float $lat2, float $lon2): float {
        $r = M_PI / 180;
        $dlat = ($lat2 - $lat1) * $r;
        $dlon = ($lon2 - $lon1) * $r;
        $a = sin($dlat / 2) ** 2 + cos($lat1 * $r) * cos($lat2 * $r) * sin($dlon / 2) ** 2;
        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
