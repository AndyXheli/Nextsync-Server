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
 * 1.22.7: copies of 4K videos made ahead of time are removed (video conversion only happens when a
 * video is played). Clean up its background job, its setting and a copy left half made; copies
 * already finished stay and are used when those videos are played.
 */
class Version12207Date20261231000000 extends SimpleMigrationStep {
    private const JOB = 'OCA\\NextSync\\BackgroundJob\\VideoPrepareJob';

    public function __construct(
        private IJobList $jobs,
        private IAppConfig $appConfig,
        private IConfig $config,
    ) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        /** @var class-string<\OCP\BackgroundJob\IJob> $job the class itself is gone */
        $job = self::JOB;
        $this->jobs->remove($job);
        $this->appConfig->deleteKey('nextsync', 'video_prepare');
        $dir = rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/')
            . '/appdata_' . $this->config->getSystemValueString('instanceid') . '/nextsync/video/prepare';
        if (!is_dir($dir)) {
            return;
        }
        // A conversion still going: stop it (only if that process really is ours).
        $pid = (int)@file_get_contents($dir . '/pid');
        $command = $pid > 0 ? @file_get_contents('/proc/' . $pid . '/cmdline') : false;
        if (is_string($command) && str_contains($command, $dir . '/')) {
            @exec('kill -KILL ' . $pid . ' 2>/dev/null');
            usleep(200000);
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
