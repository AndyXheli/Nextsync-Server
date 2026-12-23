<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IPreview;

/**
 * The admin page's "Web app and server" section: what the web app needs from this server and
 * whether it's there (ffmpeg, previews for videos and HEIC, memory cache, Recognize), plus how the
 * web app is being used (albums, shares, corrections, archive).
 */
class SetupService {
    public function __construct(
        private IConfig $config,
        private IAppManager $appManager,
        private ICacheFactory $cacheFactory,
        private IDBConnection $db,
        private VideoTranscodeService $videos,
        private PeopleService $people,
        private IPreview $preview,
        private IRootFolder $rootFolder,
        private StatsService $stats,
        private MapTilesService $tiles,
        private LibraryService $library,
        private MediaTypes $mediaTypes,
    ) {
    }

    /** @param bool $test run the thumbnail tests again instead of using the last result */
    public function info(bool $test = false): array {
        return [
            'video' => $this->videos->stats(),
            'previews' => $this->previews() + ['tests' => $this->thumbnailTests($test)],
            'memcache' => $this->memcache(),
            'recognize' => $this->recognize(),
            'apps' => $this->apps(),
            'usage' => $this->usage(),
            'php' => $this->php(),
            'db' => $this->database(),
            'cron' => $this->stats->cron(),
            'map' => $this->tiles->get() + ['addressSearch' => $this->tiles->addressSearch()],
            'checks' => $this->checks($test),
        ];
    }

    /** Phones upload in pieces of this size (both apps). */
    public const PHONE_CHUNK = 10 * 1024 * 1024;

    /**
     * Speed, upload and storage checks: library load time, file locking, APCu use, thumbnails made
     * ahead of time, upload limits for the phones' 10 MB pieces, and disk space. Kept for 10
     * minutes ("Check again" works them out again). Only reads settings and counts; changes nothing.
     */
    private function checks(bool $again): array {
        $cache = $this->cacheFactory->createLocal('nextsync-setup');
        if (!$again) {
            $hit = $cache->get('checks');
            if (is_array($hit)) {
                return $hit;
            }
        }
        $out = [
            'library' => $this->libraryLoad(),
            'locking' => [
                'enabled' => $this->config->getSystemValueBool('filelocking.enabled', true),
                'cache' => ltrim($this->config->getSystemValueString('memcache.locking', ''), '\\') ?: null,
            ],
            'apcu' => $this->apcu(),
            'thumbnails' => $this->thumbnailsReady(),
            'uploads' => $this->uploads(),
            'storage' => $this->storage(),
            'at' => time(),
        ];
        $cache->set('checks', $out, 600);
        return $out;
    }

    /** Time to load the biggest library (the same list the timeline reads). */
    private function libraryLoad(): ?array {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('user_id')->selectAlias($qb->func()->count('*'), 'n')
                ->from('nextsync_media')->groupBy('user_id')->orderBy('n', 'DESC')->setMaxResults(1);
            $row = $qb->executeQuery()->fetch();
            if (!$row) {
                return null;
            }
            $start = microtime(true);
            $items = count($this->library->index((string)$row['user_id']));
            return ['items' => $items, 'ms' => (int)round((microtime(true) - $start) * 1000)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function apcu(): ?array {
        if (!function_exists('apcu_sma_info') || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $i = @apcu_sma_info(true);
        if (!is_array($i)) {
            return null;
        }
        $total = (int)($i['num_seg'] ?? 1) * (int)($i['seg_size'] ?? 0);
        return ['total' => $total, 'free' => (int)($i['avail_mem'] ?? 0)];
    }

    /** Photos and videos that already have a thumbnail (Nextcloud's preview table, when it has one). */
    private function thumbnailsReady(): array {
        $total = 0;
        try {
            $total = $this->count('nextsync_media');
        } catch (\Throwable $e) {
        }
        $ready = null;
        try {
            if ($this->db->tableExists('previews')) {
                $qb = $this->db->getQueryBuilder();
                $qb->select($qb->func()->count($qb->createFunction('DISTINCT p.file_id'), 'n'))
                    ->from('previews', 'p')
                    ->innerJoin('p', 'nextsync_media', 'm', $qb->expr()->eq('m.fileid', 'p.file_id'));
                $ready = (int)$qb->executeQuery()->fetchOne();
            }
        } catch (\Throwable $e) {
            $ready = null;
        }
        return ['total' => $total, 'ready' => $ready];
    }

    private static function iniBytes(string $v): int {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (float)$v;
        switch (strtolower(substr($v, -1))) {
            case 'g': $n *= 1024;
                // no break
            case 'm': $n *= 1024;
                // no break
            case 'k': $n *= 1024;
        }
        return (int)$n;
    }

    /** What the phones' backups need: room for each 10 MB piece, and time to join big videos. */
    private function uploads(): array {
        $largest = 0;
        $name = null;
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.size', 'f.name')->from('filecache', 'f')
                ->innerJoin('f', 'nextsync_media', 'm', $qb->expr()->eq('m.fileid', 'f.fileid'))
                ->where($this->mediaTypes->where($qb, 'f', 'video'))
                ->orderBy('f.size', 'DESC')->setMaxResults(1);
            $row = $qb->executeQuery()->fetch();
            if ($row) {
                $largest = (int)$row['size'];
                $name = (string)$row['name'];
            }
        } catch (\Throwable $e) {
        }
        return [
            'chunk' => self::PHONE_CHUNK,
            'uploadMax' => self::iniBytes((string)ini_get('upload_max_filesize')),
            'postMax' => self::iniBytes((string)ini_get('post_max_size')),
            'maxExecution' => (int)ini_get('max_execution_time'),
            'largestVideo' => $largest,
            'largestName' => $name,
        ];
    }

    /** Space on the data folder, and what users' files, video copies and thumbnails take. */
    private function storage(): array {
        $dir = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
        $free = @disk_free_space($dir);
        $total = @disk_total_space($dir);
        $files = null;
        $thumbs = null;
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->sum('size'))->from('filecache')
                ->where($qb->expr()->eq('path_hash', $qb->createNamedParameter(md5('files'))))
                ->andWhere($qb->expr()->gt('size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
            $files = (int)$qb->executeQuery()->fetchOne();
            $iid = $this->config->getSystemValueString('instanceid', '');
            if ($iid !== '') {
                $qb = $this->db->getQueryBuilder();
                $qb->select($qb->func()->max('size'))->from('filecache')
                    ->where($qb->expr()->eq('path_hash', $qb->createNamedParameter(md5('appdata_' . $iid . '/preview'))));
                $thumbs = (int)$qb->executeQuery()->fetchOne();
            }
        } catch (\Throwable $e) {
        }
        return [
            'free' => $free === false ? null : (int)$free,
            'total' => $total === false ? null : (int)$total,
            'files' => $files,
            'thumbnails' => $thumbs,
            'videoCopies' => (int)($this->videos->stats()['bytes'] ?? 0),
        ];
    }

    /** PHP as the web server runs it (this request), which can differ from the command line. */
    private function php(): array {
        $out = [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'memoryLimit' => (string)ini_get('memory_limit'),
            'imagick' => null,
            'opcache' => null,
            'fpm' => null,
        ];
        if (class_exists(\Imagick::class)) {
            try {
                $out['imagick'] = (string)(\Imagick::getVersion()['versionString'] ?? '');
            } catch (\Throwable $e) {
                $out['imagick'] = '';
            }
        }
        if (function_exists('opcache_get_status')) {
            $o = @opcache_get_status(false);
            if (is_array($o)) {
                $mem = $o['memory_usage'] ?? [];
                $st = $o['opcache_statistics'] ?? [];
                $out['opcache'] = [
                    'enabled' => (bool)($o['opcache_enabled'] ?? false),
                    'memoryUsed' => (int)($mem['used_memory'] ?? 0),
                    'memoryFree' => (int)($mem['free_memory'] ?? 0),
                    'hitRate' => round((float)($st['opcache_hit_rate'] ?? 0), 1),
                    'restarts' => (int)($st['oom_restarts'] ?? 0),
                ];
            } else {
                $out['opcache'] = ['enabled' => false];
            }
        }
        if (function_exists('fpm_get_status')) {
            $f = @fpm_get_status();
            if (is_array($f)) {
                $out['fpm'] = [
                    'manager' => (string)($f['process-manager'] ?? ''),
                    'maxChildrenReached' => (int)($f['max-children-reached'] ?? 0),
                    'active' => (int)($f['active-processes'] ?? 0),
                    'total' => (int)($f['total-processes'] ?? 0),
                    'listenQueue' => (int)($f['listen-queue'] ?? 0),
                ];
            }
        }
        return $out;
    }

    private function database(): array {
        $type = 'unknown';
        try {
            $type = $this->db->getDatabaseProvider();
        } catch (\Throwable $e) {
            $type = $this->config->getSystemValueString('dbtype', 'unknown');
        }
        $out = ['type' => $type, 'bufferPool' => null];
        if ($type === 'mysql') {
            try {
                $out['bufferPool'] = (int)$this->db->executeQuery('SELECT @@innodb_buffer_pool_size')->fetchOne();
            } catch (\Throwable $e) {
                $out['bufferPool'] = null;
            }
        }
        return $out;
    }

    /** Enabled for at least some users. */
    private function appEnabled(string $app): bool {
        try {
            if (method_exists($this->appManager, 'isEnabledForAnyone')) {
                return $this->appManager->isEnabledForAnyone($app);
            }
            return in_array($app, $this->appManager->getEnabledApps(), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function apps(): array {
        $out = [];
        foreach (['photos', 'recognize', 'viewer', 'previewgenerator'] as $app) {
            $installed = $this->appManager->isInstalled($app);
            $out[$app] = ['installed' => $installed, 'enabled' => $installed && $this->appEnabled($app)];
        }
        return $out;
    }

    /**
     * Make a real thumbnail of one HEIC photo and one video through Nextcloud's own preview code,
     * in this web request, so problems the command line doesn't show (a different PHP, Imagick
     * build or PATH) show up here. The result is kept for 6 hours unless $again.
     */
    private function thumbnailTests(bool $again): array {
        $cache = $this->cacheFactory->createDistributed('nextsync-setup');
        $saved = $again ? null : $cache->get('thumbs');
        if (is_array($saved)) {
            return $saved;
        }
        $out = [
            'heic' => $this->thumbnailTest(['image/heic', 'image/heif']),
            'video' => $this->thumbnailTest(['video/quicktime', 'video/mp4']),
            'at' => time(),
        ];
        $cache->set('thumbs', $out, 6 * 3600);
        return $out;
    }

    private function thumbnailTest(array $mimes): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.fileid', 'f.name', 's.id')
            ->from('filecache', 'f')
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->in('m.mimetype', $qb->createNamedParameter($mimes, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
            ->orderBy('f.fileid', 'DESC')
            ->setMaxResults(5);
        foreach ($qb->executeQuery()->fetchAll() as $r) {
            $owner = HashService::ownerFromStorageId((string)$r['id']);
            if ($owner === '') {
                continue;
            }
            try {
                $node = $this->rootFolder->getUserFolder($owner)->getFirstNodeById((int)$r['fileid']);
            } catch (\Throwable $e) {
                continue;
            }
            if (!($node instanceof File)) {
                continue;
            }
            $start = microtime(true);
            try {
                $p = $this->preview->getPreview($node, 256, 256, true);
                return ['ok' => true, 'file' => (string)$r['name'], 'size' => $p->getSize(), 'ms' => (int)((microtime(true) - $start) * 1000)];
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                $prev = $e->getPrevious();
                if ($prev !== null && $prev->getMessage() !== '') {
                    $msg .= ' ' . $prev->getMessage();
                }
                return ['ok' => false, 'file' => (string)$r['name'], 'error' => mb_substr(trim($msg), 0, 300)];
            }
        }
        return null;
    }

    /** Which preview providers are on, and whether this server can actually make HEIC/video previews. */
    private function previews(): array {
        $default = ['OC\\Preview\\PNG', 'OC\\Preview\\JPEG', 'OC\\Preview\\GIF', 'OC\\Preview\\BMP', 'OC\\Preview\\XBitmap',
            'OC\\Preview\\Krita', 'OC\\Preview\\WebP', 'OC\\Preview\\MarkDown', 'OC\\Preview\\TXT', 'OC\\Preview\\OpenDocument'];
        $providers = $this->config->getSystemValue('enabledPreviewProviders', $default);
        if (!is_array($providers)) {
            $providers = $default;
        }
        $on = static fn (string $p) => in_array('OC\\Preview\\' . $p, $providers, true);
        $imagickHeic = false;
        if (extension_loaded('imagick') && class_exists(\Imagick::class)) {
            try {
                $imagickHeic = count(\Imagick::queryFormats('HEI*')) > 0;
            } catch (\Throwable $e) {
                $imagickHeic = false;
            }
        }
        return [
            'enabled' => $this->config->getSystemValueBool('enable_previews', true),
            'jpeg' => $on('JPEG'),
            'png' => $on('PNG'),
            'webp' => $on('WebP'),
            'heic' => $on('HEIC'),
            'heicSupported' => $imagickHeic,
            'movie' => $on('Movie'),
            'ffmpegForPreviews' => $this->config->getSystemValueString('preview_ffmpeg_path', '') !== '' || $this->videos->ffmpegPath() !== null,
            'maxX' => (int)$this->config->getSystemValue('preview_max_x', 4096),
            'maxY' => (int)$this->config->getSystemValue('preview_max_y', 4096),
            'imaginary' => $this->config->getSystemValueString('preview_imaginary_url', '') !== '',
            'tiff' => $on('TIFF'),
            'maxMemory' => (int)$this->config->getSystemValue('preview_max_memory', 256),
            'maxFileSize' => (int)$this->config->getSystemValue('preview_max_filesize_image', 50),
        ];
    }

    private function memcache(): array {
        $local = $this->config->getSystemValueString('memcache.local', '');
        return [
            'local' => $local === '' ? null : ltrim($local, '\\'),
            'distributed' => $this->config->getSystemValueString('memcache.distributed', '') === '' ? null : ltrim($this->config->getSystemValueString('memcache.distributed', ''), '\\'),
            'available' => $this->cacheFactory->isLocalCacheAvailable(),
        ];
    }

    private function recognize(): array {
        $installed = $this->appManager->isInstalled('recognize');
        $out = [
            'installed' => $installed,
            'enabled' => $installed && $this->appEnabled('recognize'),
            'version' => $installed ? $this->appManager->getAppVersion('recognize') : null,
            'faces' => $this->config->getAppValue('recognize', 'faces.enabled', 'false') === 'true',
            'objects' => $this->config->getAppValue('recognize', 'imagenet.enabled', 'false') === 'true',
            'people' => 0,
            'detections' => 0,
        ];
        if ($this->people->available()) {
            $out['people'] = $this->count('recognize_face_clusters');
            $out['detections'] = $this->count('recognize_face_detections');
        }
        return $out;
    }

    private function usage(): array {
        $photos = $this->db->tableExists('photos_albums') && $this->db->tableExists('photos_albums_collabs');
        if ($photos) {
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->count($qb->createFunction('DISTINCT album_id'), 'n'))->from('photos_albums_collabs')
                ->where($qb->expr()->in('collaborator_type', $qb->createNamedParameter([0, 1], IQueryBuilder::PARAM_INT_ARRAY)));
            $sharedAlbums = (int)$qb->executeQuery()->fetchOne();
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->count('*', 'n'))->from('photos_albums_collabs')
                ->where($qb->expr()->eq('collaborator_type', $qb->createNamedParameter(3, IQueryBuilder::PARAM_INT)));
            $links = (int)$qb->executeQuery()->fetchOne();
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->count($qb->createFunction('DISTINCT ' . $qb->getColumnName('user')), 'n'))->from('photos_albums');
            $albumUsers = (int)$qb->executeQuery()->fetchOne();
            $albums = $this->count('photos_albums');
            $albumPhotos = $this->count('photos_albums_files');
        } else {
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->count('*', 'n'))->from(AlbumService::ALBUMS)->where($qb->expr()->isNotNull('link_token'));
            $links = (int)$qb->executeQuery()->fetchOne();
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->count($qb->createFunction('DISTINCT album_id'), 'n'))->from(AlbumService::SHARES);
            $sharedAlbums = (int)$qb->executeQuery()->fetchOne();
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->func()->count($qb->createFunction('DISTINCT user_id'), 'n'))->from(AlbumService::ALBUMS);
            $albumUsers = (int)$qb->executeQuery()->fetchOne();
            $albums = $this->count(AlbumService::ALBUMS);
            $albumPhotos = $this->count(AlbumService::FILES);
        }
        $edits = $this->db->getQueryBuilder();
        $edits->select($edits->func()->count('*', 'n'))->from(LibraryService::EDITS)
            ->where($edits->expr()->orX($edits->expr()->isNotNull('taken'), $edits->expr()->isNotNull('lat'), $edits->expr()->eq('no_location', $edits->createNamedParameter(1, IQueryBuilder::PARAM_INT))));
        $archived = $this->db->getQueryBuilder();
        $archived->select($archived->func()->count('*', 'n'))->from(LibraryService::EDITS)
            ->where($archived->expr()->eq('archived', $archived->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        return [
            'albumsFrom' => $photos ? 'photos' : 'nextsync',
            'albums' => $albums,
            'albumPhotos' => $albumPhotos,
            'albumUsers' => $albumUsers,
            'sharedAlbums' => $sharedAlbums,
            'publicLinks' => $links,
            'corrected' => (int)$edits->executeQuery()->fetchOne(),
            'archived' => (int)$archived->executeQuery()->fetchOne(),
        ];
    }

    private function count(string $table): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from($table);
        return (int)$qb->executeQuery()->fetchOne();
    }
}
