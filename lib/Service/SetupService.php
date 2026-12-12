<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;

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
    ) {
    }

    public function info(): array {
        return [
            'video' => $this->videos->stats(),
            'previews' => $this->previews(),
            'memcache' => $this->memcache(),
            'recognize' => $this->recognize(),
            'usage' => $this->usage(),
            'php' => ['version' => PHP_VERSION, 'memoryLimit' => (string)ini_get('memory_limit')],
        ];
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
            'enabled' => $installed && $this->appManager->isEnabledForAnyone('recognize'),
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
