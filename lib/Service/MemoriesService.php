<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\AppFramework\Http;
use OCP\IDBConnection;

/**
 * Memories: "On this day", months from past years, trips and "Year in places". Worked out here
 * from the timeline and the offline place list, so the web app and both phone apps show the same
 * memories; they only draw them. Nothing is looked up outside the server.
 *
 * Familiar places of a year: towns with photos on FAMILIAR_DAYS days or more, and the town with
 * photos on the most days. A trip is one or more days in a row with photos taken more than TRIP_KM
 * from all of them. A trip ends after two days in a row back in a familiar place, or two days in a
 * row without located photos; one such day doesn't end it.
 */
class MemoriesService {
    /** How far from every familiar place a photo has to be to count as away (km; about 30 miles). */
    public const TRIP_KM = 50;
    /** A town with photos on this many days of a year is a familiar place that year. */
    public const FAMILIAR_DAYS = 10;
    /** A trip of a single day has to reach this far (km; about 60 miles), so a visit nearby isn't a trip. */
    public const DAY_TRIP_KM = 100;
    /** A trip needs this many photos and this many with a place. */
    public const TRIP_PHOTOS = 5;
    public const TRIP_LOCATED = 3;
    /** Past trips are shown around their anniversary (days either side), recent ones for this many days. */
    public const ANNIVERSARY_DAYS = 30;
    public const RECENT_DAYS = 30;
    /** At most this many trip cards in the memories row. */
    public const TRIP_CARDS = 3;
    /** A place counts as "all year" when it has photos in this many months or more. */
    public const ALL_YEAR_MONTHS = 6;

    /**
     * Version of the rules above. Raise it whenever how memories are worked out changes, so every
     * user's stored memories are worked out again on their next visit.
     */
    public const RULES = 2;

    /** @var array<string, array> */
    private array $memo = [];

    public function __construct(
        private LibraryService $library,
        private IDBConnection $db,
    ) {
    }

    /** At most this many cards in the memories row. */
    public const ROW_CARDS = 4;

    /**
     * The memories row, in order: On this day first, then the featured memory (Year in places in
     * December and January, else a recent trip; featured: true, or On this day when there's
     * neither), trips, and one card for this month in past years. At most ROW_CARDS.
     *
     * Every card: {key, kind, featured, from, to, count, cover}. kind day: {year, yearsAgo};
     * trip: {start, end, place, country, places, countries, yearsAgo (0 = recent)};
     * year: {year, towns, countries, trips, photos}; months: {month, years: [{year, yearsAgo, from,
     * to, count, cover}]} newest first. cover: a photo item (same fields as the photo lists) or null.
     */
    public function current(string $uid, string $tz, ?int $now = null): array {
        $a = $this->analysis($uid, $tz);
        $zone = $this->library->zone($tz);
        $today = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone($zone);
        [$y, $m, $d] = array_map('intval', explode('-', $today->format('Y-m-d')));

        // On this day: the most recent past year with photos on today's date
        $dayCard = null;
        $years = array_keys($a['years']);
        rsort($years);
        foreach ($years as $yy) {
            $day = self::clampDay((int)$yy, $m, $d);
            if ($yy >= $y || !isset($a['days'][$day])) {
                continue;
            }
            $info = $a['days'][$day];
            $dayCard = ['key' => 'day-' . $day, 'kind' => 'day', 'year' => (int)$yy, 'yearsAgo' => $y - (int)$yy,
                'from' => $info['from'], 'to' => $info['to'], 'count' => $info['n'], 'cover' => $this->cover($info['first'], $uid)];
            break;
        }
        // No two cards in the row share a cover photo (on 1 January, On this day, the year and the
        // month would otherwise all start with the same first photo of the year).
        $used = $dayCard ? [(int)$a['days'][self::clampDay((int)$dayCard['year'], $m, $d)]['first'] => true] : [];

        // Trips: recent ones (newest first), then anniversaries from past years
        $trips = [];
        $todayOrd = self::ordinal($today->format('Y-m-d'));
        foreach (array_reverse($a['trips']) as $t) {
            $endOrd = self::ordinal($t['end']);
            if ($endOrd <= $todayOrd && $todayOrd - $endOrd <= self::RECENT_DAYS) {
                $trips[] = $t + ['yearsAgo' => 0];
                continue;
            }
            $ty = (int)substr($t['start'], 0, 4);
            if ($ty < $y && abs(self::ordinal($t['start']) - self::ordinal(self::clampDay($ty, $m, $d))) <= self::ANNIVERSARY_DAYS) {
                $trips[] = $t + ['yearsAgo' => $y - $ty];
            }
        }
        $tripCards = [];
        foreach (array_slice($trips, 0, self::TRIP_CARDS) as $t) {
            $tripCards[] = $this->tripCard($t, $uid, $used);
        }

        // Year in places: this year in December, last year in January
        $yearCard = null;
        $recap = $m === 12 ? $y : ($m === 1 ? $y - 1 : null);
        if ($recap !== null && isset($a['years'][$recap]) && $a['years'][$recap]['towns'] > 0) {
            $yearCard = $this->yearCard($a, $recap, $uid, $used);
        }

        // This month in each of the last three years: one card
        $monthYears = [];
        for ($k = 1; $k <= 3; $k++) {
            [$from, $to] = self::monthRange($y - $k, $m, $zone);
            [$n, $firsts] = self::monthIn($a['days'], $y - $k, $m);
            if ($n > 0) {
                $monthYears[] = ['year' => $y - $k, 'yearsAgo' => $k, 'from' => $from, 'to' => $to, 'count' => $n,
                    'cover' => $this->cover(self::pick($firsts, $used), $uid)];
            }
        }
        $monthsCard = $monthYears ? ['key' => sprintf('months-%02d', $m), 'kind' => 'months', 'month' => $m, 'years' => $monthYears,
            'from' => end($monthYears)['from'], 'to' => $monthYears[0]['to'], 'count' => array_sum(array_column($monthYears, 'count')),
            'cover' => $monthYears[0]['cover']] : null;

        // On this day first; featured: the year, else a recent trip, else On this day
        $featured = $yearCard;
        if ($featured === null && $tripCards && $tripCards[0]['yearsAgo'] === 0) {
            $featured = array_shift($tripCards);
        }
        $featuredKey = ($featured ?? $dayCard)['key'] ?? null;
        $out = array_values(array_filter(array_merge([$dayCard, $featured], $tripCards, [$featured === $yearCard ? null : $yearCard, $monthsCard])));
        $out = array_slice($out, 0, self::ROW_CARDS);
        if ($monthsCard !== null && !in_array($monthsCard, $out, true) && count($out) === self::ROW_CARDS) {
            $out[self::ROW_CARDS - 1] = $monthsCard;   // looking back at this month always has a place
        }
        foreach ($out as &$card) {
            $card['featured'] = $card['key'] === $featuredKey;
        }
        unset($card);
        return $out;
    }

    /**
     * The Memories page: shelves in order, each {id, count, cards}, without empty ones.
     * highlights: the memories row (same as current()); trips: every trip, newest first; years: Year
     * in places for every year with places, newest first; onthisday: today's date in every past year
     * with photos (kind day); months: this month in every past year with photos (kind month: {year,
     * month, yearsAgo, from, to, count, cover}). Apps draw the shelves as sent.
     */
    public function page(string $uid, string $tz, ?int $now = null): array {
        $a = $this->analysis($uid, $tz);
        $zone = $this->library->zone($tz);
        $today = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone($zone);
        [$y, $m, $d] = array_map('intval', explode('-', $today->format('Y-m-d')));
        $years = array_keys($a['years']);
        sort($years);

        $onThisDay = [];
        $months = [];
        foreach (array_reverse($years) as $yy) {
            if ($yy >= $y) {
                continue;
            }
            $day = self::clampDay($yy, $m, $d);
            if (isset($a['days'][$day])) {
                $info = $a['days'][$day];
                $onThisDay[] = ['key' => 'day-' . $day, 'kind' => 'day', 'year' => $yy, 'yearsAgo' => $y - $yy,
                    'from' => $info['from'], 'to' => $info['to'], 'count' => $info['n'], 'cover' => $this->cover($info['first'], $uid)];
            }
            [$from, $to] = self::monthRange($yy, $m, $zone);
            [$n, $firsts] = self::monthIn($a['days'], $yy, $m);
            $first = $firsts[0] ?? null;
            if ($n > 0) {
                $months[] = ['key' => sprintf('month-%04d-%02d', $yy, $m), 'kind' => 'month', 'year' => $yy, 'month' => $m, 'yearsAgo' => $y - $yy,
                    'from' => $from, 'to' => $to, 'count' => $n, 'cover' => $this->cover($first, $uid)];
            }
        }
        $yearCards = [];
        foreach (array_reverse($years) as $yy) {
            if ($a['years'][$yy]['towns'] > 0) {
                $yearCards[] = $this->yearCard($a, $yy, $uid);
            }
        }
        $shelves = [
            ['id' => 'highlights', 'cards' => $this->current($uid, $tz, $now)],
            ['id' => 'trips', 'cards' => $this->trips($uid, $tz)],
            ['id' => 'years', 'cards' => $yearCards],
            ['id' => 'onthisday', 'month' => $m, 'day' => $d, 'cards' => $onThisDay],
            ['id' => 'months', 'month' => $m, 'cards' => $months],
        ];
        $out = [];
        foreach ($shelves as $s) {
            $s['cards'] = array_values(array_filter($s['cards'], static fn ($c) => $c['cover'] !== null));
            if ($s['cards']) {
                $out[] = $s + ['count' => count($s['cards'])];
            }
        }
        return $out;
    }

    /** The file ids of a trip's photos (taken away, plus ones without a place taken in between), or null. */
    public function tripIds(string $uid, string $tz, string $start): ?array {
        foreach ($this->analysis($uid, $tz)['trips'] as $t) {
            if ($t['start'] === $start) {
                return $t['ids'];
            }
        }
        return null;
    }

    /** Every trip as a card, newest first. */
    public function trips(string $uid, string $tz): array {
        return array_map(fn ($t) => $this->tripCard($t + ['yearsAgo' => null], $uid), array_reverse($this->analysis($uid, $tz)['trips']));
    }

    /** One trip by its start day (YYYY-MM-DD): the card fields plus days: [{day, from, to, count, place, country}]. */
    public function trip(string $uid, string $tz, string $start): array {
        $a = $this->analysis($uid, $tz);
        foreach ($a['trips'] as $t) {
            if ($t['start'] === $start) {
                return $this->tripCard($t, $uid) + ['days' => $t['days']];
            }
        }
        throw new FeedException('No such trip', Http::STATUS_NOT_FOUND);
    }

    /**
     * One year: {year, from, to, towns, countries, trips, photos, places: [{name, country, count,
     * month, allYear, first, cover}] in the order they were first visited, tripList: [trip cards]}.
     */
    public function year(string $uid, string $tz, int $year): array {
        $a = $this->analysis($uid, $tz);
        if (!isset($a['years'][$year])) {
            throw new FeedException('No photos that year', Http::STATUS_NOT_FOUND);
        }
        $card = $this->yearCard($a, $year, $uid);
        $places = [];
        foreach ($a['years'][$year]['places'] as $p) {
            $places[] = [
                'name' => $p['name'], 'country' => $p['country'] === '' ? null : $p['country'], 'count' => $p['count'],
                'month' => $p['month'], 'allYear' => count($p['months']) >= self::ALL_YEAR_MONTHS, 'first' => $p['first'],
                'cover' => $this->cover($p['cover'], $uid),
            ];
        }
        $trips = [];
        foreach ($a['trips'] as $t) {
            if ((int)substr($t['start'], 0, 4) === $year) {
                $trips[] = $this->tripCard($t + ['yearsAgo' => null], $uid);
            }
        }
        return $card + ['places' => $places, 'tripList' => $trips];
    }

    /** Years with located photos, newest first: [{year, towns, countries, photos, cover}]. */
    public function years(string $uid, string $tz): array {
        $a = $this->analysis($uid, $tz);
        $out = [];
        foreach ($a['years'] as $year => $info) {
            if ($info['towns'] > 0) {
                $out[] = ['year' => $year, 'towns' => $info['towns'], 'countries' => $info['countries'], 'photos' => $info['photos'],
                    'cover' => $this->cover($info['cover'], $uid)];
            }
        }
        usort($out, static fn ($p, $q) => $q['year'] <=> $p['year']);
        return $out;
    }

    // ---------------------------------------------------------------------------------------

    /**
     * The user's worked-out memories. Kept in nextsync_memories and only worked out again when
     * their photos change (fingerprint), the time zone changes or the rules change.
     */
    private function analysis(string $uid, string $tz): array {
        $version = self::RULES . ':' . $tz . ':' . ($this->library->photosFingerprint($uid) ?? 'none');
        if (isset($this->memo[$uid][$version])) {
            return $this->memo[$uid][$version];
        }
        $a = $this->stored($uid, $version);
        if ($a === null) {
            $coords = [];
            foreach ($this->library->mapPoints($uid) as [$id, $lat, $lon]) {
                $coords[$id] = [(float)$lat, (float)$lon];
            }
            $a = self::analyse($this->library->viewEntries($uid, 'timeline'), $this->library->placeMap($uid), $coords, $this->library->zone($tz));
            $this->store($uid, $version, $a);
        }
        $this->memo = [$uid => [$version => $a]];
        return $a;
    }

    private function stored(string $uid, string $version): ?array {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('version', 'data')->from(MediaIndexService::MEMORIES)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
            $result = $qb->executeQuery();
            $row = $result->fetch();
            $result->closeCursor();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($row) || (string)$row['version'] !== $version) {
            return null;
        }
        $a = json_decode((string)$row['data'], true);
        return is_array($a) && isset($a['days'], $a['trips'], $a['years']) ? $a : null;
    }

    private function store(string $uid, string $version, array $a): void {
        try {
            $data = json_encode($a, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $qb = $this->db->getQueryBuilder();
            $qb->update(MediaIndexService::MEMORIES)
                ->set('version', $qb->createNamedParameter($version))->set('data', $qb->createNamedParameter($data))
                ->set('built_at', $qb->createNamedParameter(time()))
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
            if ($qb->executeStatement() === 0) {
                $qb = $this->db->getQueryBuilder();
                $qb->insert(MediaIndexService::MEMORIES)->values([
                    'user_id' => $qb->createNamedParameter($uid), 'version' => $qb->createNamedParameter($version),
                    'data' => $qb->createNamedParameter($data), 'built_at' => $qb->createNamedParameter(time()),
                ])->executeStatement();
            }
        } catch (\Throwable $e) {
            // Another request stored them at the same moment, or the database refused: they're
            // simply worked out again next time.
        }
    }

    private function tripCard(array $t, string $uid, ?array &$used = null): array {
        $cover = $used === null ? $t['cover'] : self::pick(array_merge([$t['cover']], $t['ids'] ?? []), $used);
        return ['key' => 'trip-' . $t['start'], 'kind' => 'trip', 'start' => $t['start'], 'end' => $t['end'],
            'place' => $t['place'], 'country' => $t['country'], 'places' => $t['places'], 'countries' => $t['countries'],
            'yearsAgo' => $t['yearsAgo'] ?? null, 'from' => $t['from'], 'to' => $t['to'], 'count' => $t['count'],
            'cover' => $this->cover($cover, $uid)];
    }

    private function yearCard(array $a, int $year, string $uid, ?array &$used = null): array {
        $info = $a['years'][$year];
        $cover = $info['cover'];
        if ($used !== null) {
            // Each place's photo, most photographed first; then the first photo of each day that year.
            $cover = self::pick(array_merge($info['covers'] ?? [$info['cover']], self::monthIn($a['days'], $year, 0)[1]), $used);
        }
        return ['key' => 'year-' . $year, 'kind' => 'year', 'year' => $year, 'from' => $info['from'], 'to' => $info['to'],
            'towns' => $info['towns'], 'countries' => $info['countries'], 'trips' => $info['trips'], 'photos' => $info['photos'],
            'count' => $info['photos'], 'cover' => $this->cover($cover, $uid)];
    }

    /** The first id not used yet (marked used), or the first one when all are taken. */
    private static function pick(array $ids, array &$used): mixed {
        $ids = array_values(array_filter($ids, static fn ($id) => $id !== null));
        foreach ($ids as $id) {
            if (!isset($used[(int)$id])) {
                $used[(int)$id] = true;
                return $id;
            }
        }
        return $ids[0] ?? null;
    }

    /** A photo item for a file id (same fields as the photo lists), or null. */
    private function cover(mixed $id, string $uid): ?array {
        if (is_array($id) || $id === null) {
            return is_array($id) ? $id : null;
        }
        $items = $this->library->items([(int)$id], $uid);
        return $items[0] ?? null;
    }

    // ------------------------------------------------------------------- the working out

    /**
     * Everything the memories need, from the timeline entries ([id, taken, parent, flags], any
     * order), the places ([id => [town, countryCode]]) and coordinates ([id => [lat, lon]]):
     * days: [Y-m-d => {from, to, n, first}], trips: [...] oldest first, years: [Y => {...}],
     * entries: [[id, taken]] newest first.
     */
    public static function analyse(array $entries, array $places, array $coords, \DateTimeZone $zone): array {
        usort($entries, static fn ($p, $q) => $p[1] <=> $q[1]);
        $local = new \DateTime('@0');
        $local->setTimezone($zone);

        // Days, oldest first: their photos [id, ts, townKey|null, [lat, lon]|null]
        $days = [];
        foreach ($entries as $e) {
            [$id, $ts] = [(int)$e[0], (int)$e[1]];
            $local->setTimestamp($ts);
            $day = $local->format('Y-m-d');
            $d = $days[$day] ?? ['n' => 0, 'first' => $id, 'towns' => [], 'ids' => [], 'photos' => []];
            $d['n']++;
            $tk = null;
            if (isset($places[$id])) {
                [$town, $cc] = $places[$id];
                $tk = $town . "\t" . $cc;
                $d['towns'][$tk] = ($d['towns'][$tk] ?? 0) + 1;
                $d['ids'][$tk] ??= $id;
            }
            $d['photos'][] = [$id, $ts, $tk, $coords[$id] ?? null];
            $days[$day] = $d;
        }
        foreach ($days as $day => &$d) {
            [$d['from'], $d['to']] = self::dayRange($day, $zone);
            if ($d['towns']) {
                arsort($d['towns']);
                $d['town'] = array_key_first($d['towns']);
            } else {
                $d['town'] = null;
            }
        }
        unset($d);

        // Familiar places of each year: towns with photos on FAMILIAR_DAYS days or more, and the
        // town with photos on the most days; each by the centre of its photos that year
        $dayCount = [];
        foreach ($days as $day => $d) {
            foreach ($d['towns'] as $tk => $n) {
                $dayCount[(int)substr($day, 0, 4)][$tk] = ($dayCount[(int)substr($day, 0, 4)][$tk] ?? 0) + 1;
            }
        }
        $sums = [];
        foreach ($days as $day => $d) {
            $y = (int)substr($day, 0, 4);
            foreach ($d['photos'] as [, , $tk, $c]) {
                if ($tk !== null && $c !== null) {
                    $sums[$y][$tk][0] = ($sums[$y][$tk][0] ?? 0.0) + $c[0];
                    $sums[$y][$tk][1] = ($sums[$y][$tk][1] ?? 0.0) + $c[1];
                    $sums[$y][$tk][2] = ($sums[$y][$tk][2] ?? 0) + 1;
                }
            }
        }
        $familiar = [];
        foreach ($dayCount as $y => $counts) {
            arsort($counts);
            $top = array_key_first($counts);
            foreach ($counts as $tk => $n) {
                if (($n >= self::FAMILIAR_DAYS || $tk === $top) && isset($sums[$y][$tk])) {
                    [$la, $lo, $k] = $sums[$y][$tk];
                    $familiar[$y][] = [$la / $k, $lo / $k];
                }
            }
        }
        $familiarFor = static function (int $y) use ($familiar): array {
            if (isset($familiar[$y])) {
                return $familiar[$y];
            }
            $best = null;   // a year without its own: the nearest year that has some
            foreach (array_keys($familiar) as $fy) {
                if ($best === null || abs($fy - $y) < abs($best - $y)) {
                    $best = $fy;
                }
            }
            return $best === null ? [] : $familiar[$best];
        };

        // Each day: its photos taken away from every familiar place, and how far the furthest was.
        // A trip's photos are those, plus photos without a place taken between the day's first and
        // last photo away (so the photos at home before leaving aren't part of it).
        $awayDays = [];
        foreach ($days as $day => $d) {
            $known = $familiarFor((int)substr($day, 0, 4));
            $away = [];
            $located = 0;
            $far = 0.0;
            foreach ($d['photos'] as [$id, $ts, $tk, $c]) {
                if ($c === null) {
                    continue;
                }
                $located++;
                $km = $known ? min(array_map(static fn ($f) => self::km($f, $c), $known)) : 0.0;
                if ($km > self::TRIP_KM) {
                    $away[] = [$id, $ts, $tk];
                    $far = max($far, $km);
                }
            }
            if ($located === 0) {
                $awayDays[$day] = null;          // no located photos: neither familiar nor away
                continue;
            }
            if (!$away) {
                $awayDays[$day] = false;         // in a familiar place
                continue;
            }
            $t0 = $away[0][1];
            $t1 = end($away)[1];
            $ids = [];
            $towns = [];
            foreach ($d['photos'] as [$id, $ts, $tk, $c]) {
                if ($c === null ? ($ts >= $t0 && $ts <= $t1) : in_array($id, array_column($away, 0), true)) {
                    $ids[] = [$id, $ts, $c === null ? null : $tk];
                }
            }
            foreach ($away as [, , $tk]) {
                if ($tk !== null) {
                    $towns[$tk] = ($towns[$tk] ?? 0) + 1;
                }
            }
            arsort($towns);
            $awayDays[$day] = ['ids' => $ids, 'towns' => $towns, 'located' => count($away), 'far' => $far];
        }

        // Trips: days away in a row. A day in a familiar place or without located photos doesn't
        // end one; two such days in a row do
        $trips = [];
        $run = [];
        $lastAway = null;
        $close = static function (array $run) use (&$trips): void {
            if (!$run) {
                return;
            }
            $ids = [];
            $towns = [];
            $order = [];
            $located = 0;
            $far = 0.0;
            $list = [];
            foreach ($run as $day => $a) {
                foreach ($a['ids'] as $p) {
                    $ids[] = $p;
                }
                foreach ($a['towns'] as $tk => $n) {
                    $towns[$tk] = ($towns[$tk] ?? 0) + $n;
                    $order[$tk] ??= count($order);
                }
                $located += $a['located'];
                $far = max($far, $a['far']);
                [$tn, $tc] = $a['towns'] ? explode("\t", array_key_first($a['towns'])) : [null, ''];
                $list[] = ['day' => $day, 'from' => $a['ids'][0][1], 'to' => end($a['ids'])[1], 'count' => count($a['ids']),
                    'place' => $tn, 'country' => $tc === '' ? null : $tc];
            }
            if (count($ids) < self::TRIP_PHOTOS || $located < self::TRIP_LOCATED || !$towns
                || (count($run) === 1 && $far <= self::DAY_TRIP_KM)) {
                return;
            }
            arsort($towns);
            $main = array_key_first($towns);
            $cover = null;
            foreach ($ids as [$id, , $tk]) {
                if ($tk === $main) {
                    $cover = $id;
                    break;
                }
            }
            $cover ??= $ids[0][0];
            asort($order);
            $names = [];
            $countries = [];
            foreach (array_keys($order) as $tk) {
                [$tn, $tc] = explode("\t", $tk);
                $names[] = $tn;
                if ($tc !== '' && !in_array($tc, $countries, true)) {
                    $countries[] = $tc;
                }
            }
            [$mn, $mc] = explode("\t", $main);
            $trips[] = ['start' => array_key_first($run), 'end' => array_key_last($run), 'from' => $ids[0][1], 'to' => end($ids)[1],
                'place' => $mn, 'country' => $mc === '' ? null : $mc, 'places' => array_values(array_unique($names)), 'countries' => $countries,
                'count' => count($ids), 'cover' => $cover, 'days' => $list, 'ids' => array_column($ids, 0)];
        };
        foreach ($awayDays as $day => $a) {
            $ord = self::ordinal($day);
            if (!is_array($a)) {
                continue;
            }
            if ($run && $ord - $lastAway > 2) {
                $close($run);
                $run = [];
            }
            $run[$day] = $a;
            $lastAway = $ord;
        }
        $close($run);

        // Years
        $years = [];
        $seenBefore = [];
        foreach ($days as $day => $d) {
            $y = (int)substr($day, 0, 4);
            $yr = $years[$y] ?? ['photos' => 0, 'places' => [], 'cover' => null, 'from' => self::dayRange(sprintf('%04d-01-01', $y), $zone)[0],
                'to' => self::dayRange(sprintf('%04d-12-31', $y), $zone)[1], 'firstDay' => $day];
            $yr['photos'] += $d['n'];
            $month = (int)substr($day, 5, 2);
            foreach ($d['towns'] as $tk => $n) {
                if (!isset($yr['places'][$tk])) {
                    [$tn, $tc] = explode("\t", $tk);
                    $yr['places'][$tk] = ['name' => $tn, 'country' => $tc, 'count' => 0, 'month' => $month, 'months' => [],
                        'first' => !isset($seenBefore[$tk]), 'cover' => $d['ids'][$tk]];
                }
                $yr['places'][$tk]['count'] += $n;
                $yr['places'][$tk]['months'][$month] = true;
            }
            $years[$y] = $yr;
            foreach (array_keys($d['towns']) as $tk) {
                $seenBefore[$tk] = true;
            }
        }
        foreach ($years as $y => &$yr) {
            $yr['places'] = array_values($yr['places']);
            $yr['towns'] = count($yr['places']);
            $cc = [];
            $best = null;
            foreach ($yr['places'] as $p) {
                if ($p['country'] !== '') {
                    $cc[$p['country']] = true;
                }
                if ($best === null || $p['count'] > $best['count']) {
                    $best = $p;
                }
            }
            $yr['countries'] = count($cc);
            $yr['cover'] = $best['cover'] ?? null;
            $byCount = $yr['places'];
            usort($byCount, static fn ($p, $q) => $q['count'] <=> $p['count']);
            $yr['covers'] = array_slice(array_column($byCount, 'cover'), 0, 8);
            $yr['trips'] = count(array_filter($trips, static fn ($t) => (int)substr($t['start'], 0, 4) === $y));
        }
        unset($yr);

        foreach ($days as &$d) {
            $d = ['from' => $d['from'], 'to' => $d['to'], 'n' => $d['n'], 'first' => $d['first']];
        }
        unset($d);
        return ['days' => $days, 'trips' => $trips, 'years' => $years];
    }

    /** Start and end (Unix seconds, inclusive) of a local day. */
    public static function dayRange(string $day, \DateTimeZone $zone): array {
        $start = new \DateTimeImmutable($day . ' 00:00:00', $zone);
        return [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp() - 1];
    }

    private static function monthRange(int $y, int $m, \DateTimeZone $zone): array {
        $start = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $m), $zone);
        return [$start->getTimestamp(), $start->modify('+1 month')->getTimestamp() - 1];
    }

    /** Days since 1970-01-01 for a Y-m-d date. */
    public static function ordinal(string $day): int {
        return intdiv((new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone('UTC')))->getTimestamp(), 86400);
    }

    /** The same day in another year (29 Feb becomes 28 Feb). */
    private static function clampDay(int $y, int $m, int $d): string {
        return sprintf('%04d-%02d-%02d', $y, $m, min($d, (int)(new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t')));
    }

    /** [photo count, first photo id] for a month, from the worked-out days (local dates). */
    /** Photos in a month ($m 0: the whole year) and the first photo of each day with photos. */
    private static function monthIn(array $days, int $y, int $m): array {
        $prefix = $m === 0 ? sprintf('%04d-', $y) : sprintf('%04d-%02d-', $y, $m);
        $n = 0;
        $firsts = [];
        foreach ($days as $day => $d) {
            if (str_starts_with((string)$day, $prefix)) {
                $n += (int)$d['n'];
                $firsts[] = (int)$d['first'];
            }
        }
        return [$n, $firsts];
    }

    /** Distance in km between two [lat, lon] points. */
    public static function km(array $p, array $q): float {
        $r = M_PI / 180;
        $a = sin(($q[0] - $p[0]) * $r / 2) ** 2 + cos($p[0] * $r) * cos($q[0] * $r) * sin(($q[1] - $p[1]) * $r / 2) ** 2;
        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
