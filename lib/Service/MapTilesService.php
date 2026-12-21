<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;

/**
 * Where the web app's map gets its pictures (streets, parks, place names):
 *  - "osm" (default): OpenStreetMap's public map server. Each user's browser loads the map
 *    pictures from it directly; it sees the browser's address and the area shown, never the
 *    photos (their pins come from this server).
 *  - a tile server address with {z}/{x}/{y}, e.g. one you run yourself.
 *  - "outline": the land outline that ships with the app; nothing is loaded from elsewhere.
 * Set on the admin page (Server setup → Map).
 */
class MapTilesService {
    public const OSM = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    public const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';

    public function __construct(private IAppConfig $appConfig) {
    }

    /** @return array{mode: string, url: ?string, attribution: string, host: ?string} */
    public function get(): array {
        $value = trim($this->appConfig->getValueString('nextsync', 'map_tiles', 'osm'));
        if ($value === 'outline') {
            return ['mode' => 'outline', 'url' => null, 'attribution' => 'Natural Earth', 'host' => null];
        }
        if ($value === '' || $value === 'osm') {
            return ['mode' => 'osm', 'url' => self::OSM, 'attribution' => self::OSM_ATTRIBUTION, 'host' => 'https://tile.openstreetmap.org'];
        }
        $attribution = $this->appConfig->getValueString('nextsync', 'map_tiles_attribution', '');
        return ['mode' => 'custom', 'url' => $value, 'attribution' => $attribution, 'host' => self::host($value)];
    }

    /** Nominatim, OpenStreetMap's address search, used straight from the browser. */
    public const SEARCH_HOST = 'https://nominatim.openstreetmap.org';

    /**
     * Whether Change place can look up street addresses with OpenStreetMap. Not set: on when the
     * map itself comes from OpenStreetMap, off otherwise.
     */
    public function addressSearch(): bool {
        $v = $this->appConfig->getValueString('nextsync', 'address_search', '');
        return $v === '' ? $this->get()['mode'] === 'osm' : $v === '1';
    }

    public function setAddressSearch(bool $on): void {
        $this->appConfig->setValueString('nextsync', 'address_search', $on ? '1' : '0');
    }

    /** @throws \InvalidArgumentException */
    public function set(string $mode, string $url = '', string $attribution = ''): void {
        if ($mode === 'osm' || $mode === 'outline') {
            $this->appConfig->setValueString('nextsync', 'map_tiles', $mode);
            return;
        }
        $url = trim($url);
        if (!preg_match('#^https://[^/\s]+/\S*\{z\}\S*\{x\}\S*\{y\}#', $url)) {
            throw new \InvalidArgumentException('The address must start with https:// and contain {z}, {x} and {y}');
        }
        $this->appConfig->setValueString('nextsync', 'map_tiles', $url);
        $this->appConfig->setValueString('nextsync', 'map_tiles_attribution', mb_substr(strip_tags(trim($attribution), '<a>'), 0, 300));
    }

    /** "https://{s}.tile.example.com/..." -> "https://*.tile.example.com" for the page's image rules. */
    public static function host(string $url): ?string {
        if (!preg_match('#^(https://)([^/]+)#', $url, $m)) {
            return null;
        }
        $host = str_replace('{s}', '*', $m[2]);
        if (str_contains($host, '{')) {
            return null;
        }
        return $m[1] . $host;
    }
}
