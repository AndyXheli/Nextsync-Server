<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

/**
 * GPS position and date taken from MP4 / QuickTime (.mov, .mp4, .m4v, .3gp) videos.
 *
 * Phones store them in the "moov" box, which can be at the start or the end of the file:
 *  - iPhone: moov/meta keys + ilst  "com.apple.quicktime.location.ISO6709" and
 *            "com.apple.quicktime.creationdate" (local time with offset);
 *  - Android and older iPhones: moov/udta/©xyz (ISO 6709 string);
 *  - 3GPP cameras/apps: moov/udta/loci (16.16 fixed-point longitude, latitude, altitude);
 *  - date fallback: moov/mvhd creation time (UTC).
 * Only the box headers and the moov box are read, not the video data.
 */
class VideoMetaReader {
    /** Larger moov boxes (very long videos) are skipped rather than read into memory. */
    private const MAX_MOOV = 64 * 1024 * 1024;
    private const MAC_EPOCH = 2082844800; // seconds from 1904-01-01 to 1970-01-01

    /** @param resource $stream @return array{lat:?float, lon:?float, taken:?int, width:?int, height:?int} */
    public static function fromStream($stream): array {
        $none = ['lat' => null, 'lon' => null, 'taken' => null, 'width' => null, 'height' => null];
        $moov = self::findMoov($stream);
        return $moov === null ? $none : self::fromMoov($moov);
    }

    /** Walk the top-level boxes and return the moov box's content. */
    private static function findMoov($stream): ?string {
        $pos = 0;
        for ($i = 0; $i < 10000; $i++) {
            $head = self::readExact($stream, 8);
            if ($head === null) {
                return null;
            }
            $size = unpack('N', substr($head, 0, 4))[1];
            $type = substr($head, 4, 4);
            $headerLen = 8;
            if ($size === 1) {
                $ext = self::readExact($stream, 8);
                if ($ext === null) {
                    return null;
                }
                $size = self::uint64($ext);
                $headerLen = 16;
            } elseif ($size === 0) {
                return $type === 'moov' ? (string)stream_get_contents($stream, self::MAX_MOOV) : null; // box runs to end of file
            }
            if ($size < $headerLen) {
                return null; // not an MP4/QuickTime file
            }
            if ($i === 0 && !in_array($type, ['ftyp', 'wide', 'free', 'mdat', 'moov', 'skip', 'pnot'], true)) {
                return null;
            }
            $body = $size - $headerLen;
            if ($type === 'moov') {
                return $body > self::MAX_MOOV ? null : self::readExact($stream, $body);
            }
            if (!self::skip($stream, $body)) {
                return null;
            }
            $pos += $size;
        }
        return null;
    }

    /** @return array{lat:?float, lon:?float, taken:?int} */
    public static function fromMoov(string $moov): array {
        $lat = $lon = $taken = null;

        // iPhone: QuickTime metadata keys + ilst
        $keyed = self::quicktimeKeyed($moov);
        if (isset($keyed['com.apple.quicktime.location.ISO6709'])) {
            [$lat, $lon] = self::iso6709($keyed['com.apple.quicktime.location.ISO6709']);
        }
        if (isset($keyed['com.apple.quicktime.creationdate'])) {
            $t = strtotime($keyed['com.apple.quicktime.creationdate']);
            $taken = $t === false ? null : $t;
        }
        // Android / older: ©xyz anywhere in moov (udta, or udta/meta/ilst)
        if ($lat === null) {
            foreach (self::findBoxes($moov, "\xA9xyz") as $xyz) {
                [$lat, $lon] = self::iso6709(self::xyzText($xyz));
                if ($lat !== null) {
                    break;
                }
            }
        }
        // 3GPP: loci
        if ($lat === null) {
            foreach (self::findBoxes($moov, 'loci') as $loci) {
                [$lat, $lon] = self::loci($loci);
                if ($lat !== null) {
                    break;
                }
            }
        }
        // Date fallback: mvhd creation time (UTC); 0 means "not set"
        if ($taken === null) {
            $mvhd = self::findBoxes($moov, 'mvhd')[0] ?? null;
            if ($mvhd !== null && strlen($mvhd) >= 12) {
                $version = ord($mvhd[0]);
                $secs = $version === 1 ? self::uint64(substr($mvhd, 4, 8)) : unpack('N', substr($mvhd, 4, 4))[1];
                $t = $secs - self::MAC_EPOCH;
                if ($secs > 0 && $t > 31536000 && $t < time() + 86400 * 366) {
                    $taken = $t;
                }
            }
        }
        if ($lat !== null && (abs($lat) > 90 || abs($lon) > 180 || ($lat == 0.0 && $lon == 0.0))) {
            $lat = $lon = null;
        }
        [$w, $h] = self::videoSize($moov);
        return ['lat' => $lat === null ? null : round($lat, 7), 'lon' => $lon === null ? null : round($lon, 7),
            'taken' => $taken, 'width' => $w, 'height' => $h];
    }

    /**
     * Size of the video track as shown: tkhd width/height (16.16), swapped when its matrix
     * rotates the picture 90 or 270 degrees (portrait phone videos).
     * @return array{0:?int, 1:?int}
     */
    private static function videoSize(string $moov): array {
        foreach (self::children($moov) as [$t, $trak]) {
            if ($t !== 'trak') {
                continue;
            }
            $isVideo = false;
            foreach (self::findBoxes($trak, 'hdlr') as $hdlr) {
                if (substr($hdlr, 8, 4) === 'vide') {
                    $isVideo = true;
                }
            }
            $tkhd = self::findBoxes($trak, 'tkhd')[0] ?? null;
            if (!$isVideo || $tkhd === null) {
                continue;
            }
            $v1 = ord($tkhd[0]) === 1;
            $matrixAt = $v1 ? 52 : 40;          // after version/flags, times, ids, duration, layer, volume...
            $sizeAt = $matrixAt + 36;
            if (strlen($tkhd) < $sizeAt + 8) {
                continue;
            }
            $w = (int)round(unpack('N', substr($tkhd, $sizeAt, 4))[1] / 65536);
            $h = (int)round(unpack('N', substr($tkhd, $sizeAt + 4, 4))[1] / 65536);
            $a = unpack('N', substr($tkhd, $matrixAt, 4))[1];
            $b = unpack('N', substr($tkhd, $matrixAt + 4, 4))[1];
            if ($a === 0 && $b !== 0) {          // 90 or 270 degree rotation
                [$w, $h] = [$h, $w];
            }
            if ($w > 0 && $h > 0) {
                return [$w, $h];
            }
        }
        return [null, null];
    }

    /** QuickTime "mdta" metadata: key name => string value. */
    private static function quicktimeKeyed(string $moov): array {
        $out = [];
        foreach (self::findBoxes($moov, 'meta') as $meta) {
            // QuickTime meta is a plain container; ISO meta has 4 bytes of version/flags first.
            $inner = substr($meta, 4, 4) === 'hdlr' ? $meta : substr($meta, 4);
            $children = self::children($inner);
            $keysBox = null;
            $ilst = null;
            foreach ($children as [$t, $c]) {
                if ($t === 'keys') {
                    $keysBox = $c;
                } elseif ($t === 'ilst') {
                    $ilst = $c;
                }
            }
            if ($keysBox === null || $ilst === null || strlen($keysBox) < 8) {
                continue;
            }
            $keys = [];
            $count = unpack('N', substr($keysBox, 4, 4))[1];
            $p = 8;
            for ($i = 1; $i <= $count && $p + 8 <= strlen($keysBox); $i++) {
                $size = unpack('N', substr($keysBox, $p, 4))[1];
                if ($size < 8) {
                    break;
                }
                $keys[$i] = substr($keysBox, $p + 8, $size - 8);
                $p += $size;
            }
            foreach (self::children($ilst) as [$t, $c]) {
                $index = unpack('N', $t)[1];
                if (!isset($keys[$index])) {
                    continue;
                }
                foreach (self::children($c) as [$dt, $dc]) {
                    if ($dt === 'data' && strlen($dc) >= 8) {
                        $out[$keys[$index]] = rtrim(substr($dc, 8), "\0");
                    }
                }
            }
        }
        return $out;
    }

    /** Text of a ©xyz box: either QuickTime style (len, lang, text) or ilst style (a data box). */
    private static function xyzText(string $c): string {
        foreach (self::children($c) as [$t, $dc]) {
            if ($t === 'data' && strlen($dc) >= 8) {
                return rtrim(substr($dc, 8), "\0");
            }
        }
        if (strlen($c) >= 4) {
            $len = unpack('n', substr($c, 0, 2))[1];
            return substr($c, 4, $len);
        }
        return '';
    }

    /**
     * 3GPP location box: version/flags(4), language(2), name (NUL-terminated), role(1),
     * longitude, latitude, altitude (each signed 16.16 fixed point).
     */
    private static function loci(string $c): array {
        if (strlen($c) < 7) {
            return [null, null];
        }
        $end = strpos($c, "\0", 6);
        if ($end === false) {
            return [null, null];
        }
        $p = $end + 1 + 1; // after the name's NUL and the role byte
        if ($p + 8 > strlen($c)) {
            return [null, null];
        }
        $fixed = static function (string $b): float {
            $v = unpack('N', $b)[1];
            if ($v >= 0x80000000) {
                $v -= 0x100000000;
            }
            return $v / 65536;
        };
        return [round($fixed(substr($c, $p + 4, 4)), 6), round($fixed(substr($c, $p, 4)), 6)];
    }

    /** "+41.6127-087.8012+180.000/" -> [41.6127, -87.8012]. Also handles ±DDMM.MMM / ±DDMMSS forms. */
    public static function iso6709(string $s): array {
        if (!preg_match('/^\s*([+-]\d+(?:\.\d+)?)([+-]\d+(?:\.\d+)?)/', $s, $m)) {
            return [null, null];
        }
        return [self::iso6709Part($m[1], 2), self::iso6709Part($m[2], 3)];
    }

    private static function iso6709Part(string $v, int $degDigits): ?float {
        $sign = $v[0] === '-' ? -1 : 1;
        $num = substr($v, 1);
        $int = strstr($num, '.', true);
        $int = $int === false ? $num : $int;
        $frac = substr($num, strlen($int));
        $len = strlen($int);
        if ($len <= $degDigits) {
            return $sign * (float)$num;                                   // ±DD.DDD
        }
        if ($len === $degDigits + 2) {                                    // ±DDMM.MMM
            return $sign * ((float)substr($int, 0, $degDigits) + (float)(substr($int, $degDigits) . $frac) / 60);
        }
        if ($len === $degDigits + 4) {                                    // ±DDMMSS.SSS
            return $sign * ((float)substr($int, 0, $degDigits) + (float)substr($int, $degDigits, 2) / 60
                + (float)(substr($int, $degDigits + 2) . $frac) / 3600);
        }
        return null;
    }

    // ------------------------------------------------------------------ box helpers

    /** Direct child boxes: list of [type, content]. */
    private static function children(string $data): array {
        $out = [];
        $p = 0;
        $n = strlen($data);
        while ($p + 8 <= $n) {
            $size = unpack('N', substr($data, $p, 4))[1];
            $type = substr($data, $p + 4, 4);
            $h = 8;
            if ($size === 1 && $p + 16 <= $n) {
                $size = self::uint64(substr($data, $p + 8, 8));
                $h = 16;
            } elseif ($size === 0) {
                $size = $n - $p;
            }
            if ($size < $h || $p + $size > $n) {
                break;
            }
            $out[] = [$type, substr($data, $p + $h, $size - $h)];
            $p += $size;
        }
        return $out;
    }

    private const CONTAINERS = ['moov', 'trak', 'mdia', 'minf', 'udta', 'edts', 'stbl', 'dinf'];

    /** Every box of this type inside $data, searching containers (and meta) recursively. */
    private static function findBoxes(string $data, string $type, int $depth = 0): array {
        $found = [];
        if ($depth > 8) {
            return $found;
        }
        foreach (self::children($data) as [$t, $c]) {
            if ($t === $type) {
                $found[] = $c;
            }
            if (in_array($t, self::CONTAINERS, true)) {
                array_push($found, ...self::findBoxes($c, $type, $depth + 1));
            } elseif ($t === 'meta') {
                $inner = substr($c, 4, 4) === 'hdlr' ? $c : substr($c, 4);
                array_push($found, ...self::findBoxes($inner, $type, $depth + 1));
            } elseif ($t === 'ilst') {
                array_push($found, ...self::findBoxes($c, $type, $depth + 1));
            }
        }
        return $found;
    }

    private static function uint64(string $b): int {
        $p = unpack('N2', $b);
        return ($p[1] << 32) | $p[2];
    }

    private static function readExact($stream, int $n): ?string {
        $buf = '';
        while (strlen($buf) < $n && !feof($stream)) {
            $chunk = fread($stream, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }
        return strlen($buf) === $n ? $buf : null;
    }

    /** Skip forward: seek when the stream allows it, otherwise read and discard. */
    private static function skip($stream, int $n): bool {
        if ($n === 0) {
            return true;
        }
        $meta = stream_get_meta_data($stream);
        if (!empty($meta['seekable']) && fseek($stream, $n, SEEK_CUR) === 0) {
            return true;
        }
        while ($n > 0) {
            $chunk = fread($stream, min($n, 1024 * 1024));
            if ($chunk === false || $chunk === '') {
                return false;
            }
            $n -= strlen($chunk);
        }
        return true;
    }
}
