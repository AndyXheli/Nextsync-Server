<?php

declare(strict_types=1);

namespace OCA\NextSync;

use OCP\Capabilities\ICapability;

/**
 * Shows up in /ocs/v1.php/cloud/capabilities so the phone can tell the server app is installed.
 */
class Capabilities implements ICapability {
    public function __construct(
        private Service\VideoTranscodeService $videos,
        private Service\DriveAccessService $drive,
    ) {
    }

    public function getCapabilities(): array {
        return [
            'nextsync' => [
                'hashes' => true,
                'algorithm' => 'sha1',
                'api-version' => 1,
                'check-max' => Service\HashService::CHECK_MAX,
                // GET /api/v1/index: the user's fingerprinting progress (backup waits for it).
                'index' => 1,
                // The server tags Live Photo pairs in Nextcloud itself (files-live-photo metadata),
                // new uploads included: phones skip their own tagging when this is set.
                'live-photo-tagging' => 1,
                // GET /index.php/apps/nextsync/video/{fileId}/index.m3u8: a smaller HLS copy of a
                // video (needs ffmpeg on the server; 0 when it isn't there or is turned off).
                'video-transcode' => $this->videos->available() ? 1 : 0,
                // 1.19.0: the library API (photos by date, folders, map, people, tags, edits,
                // archive) and albums with sharing. Feed items carry the user's corrected date
                // and location, and "archived".
                'library' => 1,
                'albums' => 1,
                // Drive tab in the phone apps (files, sharing, documents): 1 when the admin turned
                // it on for this user (Server setup → Drive), else 0. Photos is always on.
                'drive' => $this->drive->enabledForCurrentUser() ? 1 : 0,
                'feed' => [
                    'version' => Service\FeedService::VERSION,
                    'page-max' => Service\FeedService::PAGE_MAX,
                    'retention-days' => Service\ChangeLogService::RETENTION_DAYS,
                ],
            ],
        ];
    }
}
