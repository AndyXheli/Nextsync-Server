<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.18.0: video conversion (added in 1.17.0) is removed. Clean up what it left behind: its
 * background job, its settings and the converted copies in the app's data folder.
 */
class Version11800Date20261211000000 extends SimpleMigrationStep {
    private const JOB = 'OCA\\NextSync\\BackgroundJob\\VideoCacheJob';

    public function __construct(
        private IJobList $jobs,
        private IAppConfig $appConfig,
        private IConfig $config,
    ) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $this->jobs->remove(self::JOB);
        foreach (['video_transcode', 'video_cache_gb'] as $key) {
            $this->appConfig->deleteKey('nextsync', $key);
        }
        $dir = rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/')
            . '/appdata_' . $this->config->getSystemValueString('instanceid') . '/nextsync/video';
        if (is_dir($dir)) {
            $bytes = self::remove($dir);
            $output->info(sprintf('NextSync: removed converted video copies (%.1f MB)', $bytes / 1048576));
        }
    }

    /** Delete a folder and everything in it; returns the bytes freed. */
    private static function remove(string $dir): int {
        $bytes = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                $bytes += (int)$item->getSize();
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
        return $bytes;
    }
}
