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

    /**
     * Towns whose name contains $query (any letters, accents ignored), best matches first: the
     * whole name, then names starting with it, then a word starting with it. Towns in $region
     * (two-letter country code) come first among equals, and towns in $known ("name|CC" keys, e.g.
     * where the user's photos are) before those. Read from the same offline list; nothing is looked
     * up elsewhere.
     *
     * @param array<string, true> $known
     * @return list<array{name:string,country:string,lat:float,lon:float}>
     */
    public function search(string $query, int $limit = 10, string $region = '', array $known = []): array {
        $q = self::fold(trim($query));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $data = $this->foldedList();
        if ($data === '') {
            return [];
        }
        $region = strtoupper($region);
        preg_match_all('/^([^\t\n]*' . preg_quote($q, '/') . '[^\t\n]*)\t([^\t\n]*)\t([^\t\n]*)\t([^\t\n]*)\t([^\t\n]*)$/m', $data, $m, PREG_SET_ORDER);
        $hits = [];
        foreach ($m as [, $folded, $lat, $lon, $name, $cc]) {
            if ($folded === $q) {
                $score = 0;
            } elseif (str_starts_with($folded, $q)) {
                $score = 2;
            } elseif (preg_match('/[\s\-\'(]' . preg_quote($q, '/') . '/', $folded)) {
                $score = 4;
            } else {
                $score = 6;
            }
            if ($region !== '' && $cc === $region) {
                $score--;
            }
            if (isset($known[$name . '|' . $cc])) {
                $score -= 2;
            }
            $hits[] = [$score, strlen($folded), $name, $cc, (float)$lat, (float)$lon];
        }
        usort($hits, fn ($a, $b) => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);
        $out = [];
        $seen = [];
        foreach ($hits as [, , $name, $cc, $lat, $lon]) {
            // The list has a few near-copies of one town (a city and its centre): keep one.
            $key = $name . '|' . $cc . '|' . round($lat) . '|' . round($lon);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['name' => $name, 'country' => $cc, 'lat' => $lat, 'lon' => $lon];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Lower case, accents and other scripts written in plain Latin letters where possible. */
    private static function fold(string $s): string {
        if (function_exists('transliterator_transliterate')) {
            $t = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $s);
            if (is_string($t)) {
                return $t;
            }
        }
        return mb_strtolower($s);
    }

    /**
     * The list as "folded name, lat, lon, name, country" lines, made once per list and kept in
     * the server's temp folder (about 8 MB), so each search is one pass over it.
     */
    private function foldedList(): string {
        $src = $this->dir . '/places.tsv';
        $mtime = @filemtime($src);
        if ($mtime === false) {
            return '';
        }
        $tmp = sys_get_temp_dir() . '/nextsync-places-' . md5($src . ':' . $mtime . ':' . filesize($src)) . '.tsv';
        $data = @file_get_contents($tmp);
        if (is_string($data) && $data !== '') {
            return $data;
        }
        $rows = [];
        $names = [];
        foreach (explode("\n", (string)@file_get_contents($src)) as $line) {
            $p = explode("\t", $line);
            if (count($p) >= 3 && $p[2] !== '') {
                $rows[] = $p;
                $names[] = str_replace("\n", ' ', $p[2]);
            }
        }
        // One call for all names (much faster than one per name).
        $folded = explode("\n", self::fold(implode("\n", $names)));
        if (count($folded) !== count($rows)) {
            $folded = array_map(fn ($n) => mb_strtolower($n), $names);
        }
        $out = '';
        foreach ($rows as $i => $p) {
            $out .= str_replace("\t", ' ', $folded[$i]) . "\t" . $p[0] . "\t" . $p[1] . "\t" . $p[2] . "\t" . strtoupper(trim($p[3] ?? '')) . "\n";
        }
        @file_put_contents($tmp . '.' . getmypid(), $out) && @rename($tmp . '.' . getmypid(), $tmp);
        return $out;
    }

    private static function km(float $lat1, float $lon1, float $lat2, float $lon2): float {
        $r = M_PI / 180;
        $dlat = ($lat2 - $lat1) * $r;
        $dlon = ($lon2 - $lon1) * $r;
        $a = sin($dlat / 2) ** 2 + cos($lat1 * $r) * cos($lat2 * $r) * sin($dlon / 2) ** 2;
        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
