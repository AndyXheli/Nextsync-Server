<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

/**
 * GPS position and date taken from an image's EXIF, read from the first bytes of the file.
 *
 * PHP's exif_read_data() only understands JPEG and TIFF. For HEIC/HEIF, AVIF, PNG, WebP and raw
 * formats the EXIF block (a TIFF structure) is found in the bytes and wrapped in a minimal JPEG
 * so exif_read_data() can parse it.
 */
class ExifReader {
    /** How much of the start of the file to keep for EXIF. JPEG EXIF is in the first 64 KB; HEIC usually early too. */
    public const HEAD_BYTES = 2 * 1024 * 1024;

    /** @return array{lat:?float, lon:?float, taken:?int, width:?int, height:?int, screenshot:bool} */
    public static function fromHead(string $head): array {
        $none = ['lat' => null, 'lon' => null, 'taken' => null, 'width' => null, 'height' => null, 'screenshot' => self::screenshotMark($head, null)];
        if ($head === '') {
            return $none;
        }
        [$w, $h] = self::size($head);
        if (!function_exists('exif_read_data')) {
            return ['width' => $w, 'height' => $h] + $none;
        }
        $data = null;
        // JPEG (FFD8) and TIFF-based files can be read as they are.
        if (str_starts_with($head, "\xFF\xD8") || str_starts_with($head, "II*\0") || str_starts_with($head, "MM\0*")) {
            $data = self::read($head);
        }
        if (!self::useful($data)) {
            $tiff = self::findTiff($head);
            if ($tiff !== null) {
                $data = self::read(self::wrapAsJpeg($tiff));
            }
        }
        if (!is_array($data)) {
            return ['width' => $w, 'height' => $h] + $none;
        }
        // EXIF orientation 5-8 means the picture is shown rotated 90 degrees: report it as seen.
        $orientation = (int)($data['Orientation'] ?? $data['IFD0']['Orientation'] ?? 1);
        if ($w !== null && $orientation >= 5 && $orientation <= 8) {
            [$w, $h] = [$h, $w];
        }
        [$lat, $lon] = self::gps($data);
        return ['lat' => $lat, 'lon' => $lon, 'taken' => self::taken($data), 'width' => $w, 'height' => $h, 'screenshot' => self::screenshotMark($head, $data)];
    }

    /**
     * iPhone (and iPad) screenshots say "Screenshot" in the EXIF comment, also kept in the XMP
     * part as exif:UserComment. Only those two places count, not the word anywhere in the file.
     */
    public static function screenshotMark(string $head, ?array $data): bool {
        $comment = (string)($data['UserComment'] ?? $data['COMPUTED']['UserComment'] ?? $data['EXIF']['UserComment'] ?? '');
        if ($comment !== '' && stripos($comment, 'Screenshot') !== false) {
            return true;
        }
        return (bool)preg_match('~UserComment[^>]*>\s*(?:<rdf:Alt>\s*<rdf:li[^>]*>\s*)?Screenshot\b~i', substr($head, 0, 512 * 1024))
            || (bool)preg_match('~exif:UserComment="Screenshot"~i', substr($head, 0, 512 * 1024));
    }

    /**
     * Pixel size from the start of the file: PHP's reader for JPEG/PNG/GIF/WebP/BMP/TIFF,
     * the largest "ispe" (image spatial extent) record for HEIC/HEIF/AVIF.
     * @return array{0:?int, 1:?int}
     */
    public static function size(string $head): array {
        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($head);
            if (is_array($info) && $info[0] > 0 && $info[1] > 0) {
                return [(int)$info[0], (int)$info[1]];
            }
        }
        $best = [null, null];
        $area = 0;
        $p = 0;
        while (($p = strpos($head, 'ispe', $p)) !== false) {
            if ($p >= 4 && $p + 16 <= strlen($head)) {
                $vals = unpack('Nw/Nh', substr($head, $p + 8, 8));
                if ($vals['w'] > 0 && $vals['h'] > 0 && $vals['w'] < 100000 && $vals['h'] < 100000 && $vals['w'] * $vals['h'] > $area) {
                    $area = $vals['w'] * $vals['h'];
                    $best = [$vals['w'], $vals['h']];
                }
            }
            $p += 4;
        }
        return $best;
    }

    private static function read(string $bytes): ?array {
        $s = fopen('php://memory', 'r+b');
        if ($s === false) {
            return null;
        }
        fwrite($s, $bytes);
        rewind($s);
        try {
            $d = @exif_read_data($s, null, false, false);
        } catch (\Throwable $e) {
            $d = false;
        }
        fclose($s);
        return is_array($d) ? $d : null;
    }

    private static function useful(?array $d): bool {
        return is_array($d) && (isset($d['GPSLatitude']) || isset($d['DateTimeOriginal']) || isset($d['DateTimeDigitized']));
    }

    /** The EXIF TIFF block inside a non-JPEG container ("Exif\0\0" + TIFF header, or a bare TIFF header). */
    private static function findTiff(string $head): ?string {
        foreach (["Exif\0\0II*\0", "Exif\0\0MM\0*"] as $marker) {
            $p = strpos($head, $marker);
            if ($p !== false) {
                return substr($head, $p + 6, 65000);
            }
        }
        foreach (["II*\0\x08\0\0\0", "MM\0*\0\0\0\x08"] as $marker) {
            $p = strpos($head, $marker);
            if ($p !== false) {
                return substr($head, $p, 65000);
            }
        }
        return null;
    }

    /** A valid 1x1 JPEG: exif_read_data() rejects a JPEG without image data. */
    private const TINY_JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAFA3PEY8MlBGQUZaVVBfeMiCeG5uePWvuZHI////////////////////////////////////////////////////wAALCAABAAEBAREA/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/9oACAEBAAA/AKVf/9k=';

    private static function wrapAsJpeg(string $tiff): string {
        $payload = "Exif\0\0" . $tiff;
        $jpeg = (string)base64_decode(self::TINY_JPEG);
        // SOI, then our APP1 (EXIF), then the rest of the tiny image.
        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    /** @return array{0:?float, 1:?float} */
    private static function gps(array $d): array {
        if (!isset($d['GPSLatitude'], $d['GPSLongitude']) || !is_array($d['GPSLatitude']) || !is_array($d['GPSLongitude'])) {
            return [null, null];
        }
        $lat = self::dms($d['GPSLatitude']);
        $lon = self::dms($d['GPSLongitude']);
        if ($lat === null || $lon === null) {
            return [null, null];
        }
        if (strtoupper(trim((string)($d['GPSLatitudeRef'] ?? 'N'))) === 'S') {
            $lat = -$lat;
        }
        if (strtoupper(trim((string)($d['GPSLongitudeRef'] ?? 'E'))) === 'W') {
            $lon = -$lon;
        }
        // 0,0 is what cameras write when they had no fix.
        if (abs($lat) > 90 || abs($lon) > 180 || ($lat == 0.0 && $lon == 0.0)) {
            return [null, null];
        }
        return [round($lat, 7), round($lon, 7)];
    }

    private static function dms(array $parts): ?float {
        $v = 0.0;
        foreach (array_values($parts) as $i => $p) {
            if ($i > 2) {
                break;
            }
            $n = self::rational($p);
            if ($n === null) {
                return null;
            }
            $v += $n / (60 ** $i);
        }
        return $v;
    }

    private static function rational(mixed $p): ?float {
        if (is_int($p) || is_float($p)) {
            return (float)$p;
        }
        if (!is_string($p)) {
            return null;
        }
        if (str_contains($p, '/')) {
            [$a, $b] = explode('/', $p, 2);
            return is_numeric($a) && is_numeric($b) && (float)$b != 0.0 ? (float)$a / (float)$b : null;
        }
        return is_numeric($p) ? (float)$p : null;
    }

    /** DateTimeOriginal (else DateTimeDigitized), in its OffsetTime if given, else UTC. */
    private static function taken(array $d): ?int {
        foreach ([['DateTimeOriginal', 'OffsetTimeOriginal'], ['DateTimeDigitized', 'OffsetTimeDigitized']] as [$k, $off]) {
            $v = trim((string)($d[$k] ?? ''), " \0");
            if ($v === '' || str_starts_with($v, '0000')) {
                continue;
            }
            $tz = 'UTC';
            // PHP names the offset tags only in newer versions; older ones say "UndefinedTag:0x9011/0x9012".
            $offTag = $off === 'OffsetTimeOriginal' ? 'UndefinedTag:0x9011' : 'UndefinedTag:0x9012';
            $o = trim((string)($d[$off] ?? $d[$offTag] ?? ''), " \0");
            if (preg_match('/^[+-]\d{2}:\d{2}$/', $o)) {
                $tz = $o;
            }
            try {
                $dt = \DateTimeImmutable::createFromFormat('Y:m:d H:i:s', substr($v, 0, 19), new \DateTimeZone($tz));
            } catch (\Throwable $e) {
                $dt = false;
            }
            if ($dt !== false) {
                return $dt->getTimestamp();
            }
        }
        return null;
    }
}
