<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\ActivityService;
use OCA\NextSync\Service\ChangeLogService;
use OCA\NextSync\Service\HashService;
use OCA\NextSync\Service\LocationStatsService;
use OCA\NextSync\Service\StatsService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** occ nextsync:status - how many photos/videos are hashed and how many are left. */
class StatusCommand extends Command {
    public function __construct(
        private HashService $hashes,
        private ActivityService $activity,
        private StatsService $stats,
        private ChangeLogService $changes,
        private LocationStatsService $location,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('nextsync:status')->setDescription('Show how many photos and videos have been hashed')
            ->addOption('failed', null, InputOption::VALUE_NONE, 'List the files that could not be hashed: where they are and why')
            ->addOption('location', null, InputOption::VALUE_NONE, 'Explain the "No location" count: reasons, file types and a random sample to check by hand');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        if ($input->getOption('failed')) {
            return $this->listFailed($output);
        }
        if ($input->getOption('location')) {
            return $this->explainLocation($output);
        }
        $counts = $this->hashes->counts();
        $output->writeln('Hashed:  ' . $counts['hashed']);
        $output->writeln('Pending: ' . $this->hashes->pendingCount() . ' (includes ' . $counts['unverified'] . ' from uploads, usable now, waiting to be confirmed, and '
            . $counts['exifPending'] . ' already-hashed images waiting for an EXIF read)');
        $output->writeln('Failed:  ' . $counts['failed'] . ' (unreadable; retried when the file changes)');
        $output->writeln('');

        $cron = $this->stats->cron();
        $output->writeln('Nextcloud cron:      ' . self::when($cron['lastRun']) . ' (mode: ' . $cron['mode'] . ')');
        $a = $this->activity->get();
        $output->writeln('Last upload hashed:  ' . self::when($a['lastUpload']));
        $fc = $this->stats->fullCheckState();
        if ($fc['active']) {
            $output->writeln(sprintf('Full check:          running, %d of %d files checked, %d corrected', $fc['done'], $fc['total'], $fc['corrected']));
        } elseif ($fc['finished'] > 0) {
            $output->writeln(sprintf('Full check:          %s %s, %d of %d files checked, %d corrected',
                $fc['stopped'] ? 'stopped' : 'finished', self::when($fc['finished']), $fc['done'], $fc['total'], $fc['corrected']));
        }
        $loc = $this->location->get(true);
        $output->writeln(sprintf('Location:            %d of %d with GPS (%d from Nextcloud, %d from EXIF), %d with a date taken, %d places',
            $loc['gps']['nextcloud'] + $loc['gps']['exif'], $loc['total'], $loc['gps']['nextcloud'], $loc['gps']['exif'],
            $loc['date']['nextcloud'] + $loc['date']['exif'], $loc['placeCount']));
        $feed = $this->changes->stats();
        $output->writeln('Media feed log:      ' . $feed['entries'] . ' changes kept, oldest ' . self::when($feed['oldest']) . ' (30-day retention)');
        if ($a['now'] !== null) {
            $output->writeln(sprintf('Running now:         %s, %d files so far, current: %s',
                $a['now']['source'], $a['now']['done'], $a['now']['current'] ?: '-'));
        }
        $output->writeln('');
        $output->writeln('Recent runs:');
        $history = array_slice($a['history'], 0, 10);
        if ($history === []) {
            $output->writeln('  none yet (the background job runs every 5 minutes, when Nextcloud cron runs)');
        }
        foreach ($history as $r) {
            $output->writeln(sprintf('  %s  %-16s %s', date('Y-m-d H:i:s', (int)$r['finished']), $r['source'], self::summary($r)));
        }
        return self::SUCCESS;
    }

    private function explainLocation(OutputInterface $output): int {
        $loc = $this->location->get(true);
        $total = max(1, $loc['total']);
        $pct = static fn (int $n) => sprintf('%d (%.0f%%)', $n, 100 * $n / $total);
        $output->writeln('Photos and videos: ' . $loc['total']);
        $output->writeln('  With a location from Nextcloud (Photos app): ' . $pct($loc['gps']['nextcloud']));
        $output->writeln('  With a location from NextSync\'s EXIF read:   ' . $pct($loc['gps']['exif']));
        $output->writeln('  No location:                                 ' . $pct($loc['gps']['none']));
        $nl = $loc['noLocation'] ?? null;
        if ($nl === null || $loc['gps']['none'] === 0) {
            return self::SUCCESS;
        }
        $output->writeln('');
        $output->writeln('Why they have no location:');
        $labels = [
            'video' => 'Videos: GPS is not read from video files (by Nextcloud or NextSync), so these may have one',
            'notRead' => 'Photos whose EXIF has not been read yet: run occ nextsync:delta, then check again',
            'cameraNoGps' => 'Photos with camera EXIF (a date taken) but no GPS: taken with location turned off',
            'noExif' => 'Images with no camera EXIF at all: screenshots, saved/downloaded or edited/exported images',
        ];
        foreach ($labels as $k => $label) {
            $output->writeln(sprintf('  %8d  %s', $nl['why'][$k] ?? 0, $label));
        }
        $output->writeln('');
        $output->writeln('By file type: ' . implode(', ', array_map(static fn ($e, $n) => ".$e $n", array_keys($nl['byExt']), $nl['byExt'])));
        $output->writeln('');
        $output->writeln('Random sample, to check by hand (exiftool shows any GPS the file really has):');
        foreach ($nl['sample'] as $f) {
            $disk = $this->hashes->diskPath($f['storage'] ?? '', $f['internal'] ?? '');
            $output->writeln('  [' . $f['reason'] . '] ' . $f['user'] . ': ' . $f['path']);
            if ($disk !== null) {
                $output->writeln('      exiftool -GPSPosition -DateTimeOriginal ' . escapeshellarg($disk));
            }
        }
        $output->writeln('');
        $output->writeln('If exiftool shows a GPS position for a [cameraNoGps] or [noExif] file, NextSync missed it: please report the file type.');
        return self::SUCCESS;
    }

    private function listFailed(OutputInterface $output): int {
        $files = $this->hashes->failedFiles(500);
        if ($files === []) {
            $output->writeln('No files failed. Everything that could be hashed has been.');
            return self::SUCCESS;
        }
        $output->writeln(count($files) . ' file(s) could not be hashed' . (count($files) === 500 ? ' (showing the newest 500)' : '') . ':');
        foreach ($files as $f) {
            $output->writeln('');
            $output->writeln('  ' . ($f['user'] !== '' ? $f['user'] . ': ' : '') . $f['path'] . '  (file id ' . $f['fileId'] . ', ' . $f['size'] . ' bytes)');
            if ($f['disk'] !== null) {
                $output->writeln('    on disk: ' . $f['disk']);
            }
            $output->writeln('    why:     ' . $f['reason']);
            $output->writeln('    when:    ' . self::when($f['at']));
        }
        $output->writeln('');
        $output->writeln('Fix or remove the files, then use "Retry unreadable files" on the admin page (or run occ nextsync:delta after editing them).');
        return self::SUCCESS;
    }

    private static function when(int $ts): string {
        if ($ts <= 0) {
            return 'never';
        }
        $ago = time() - $ts;
        $rel = $ago < 60 ? $ago . 's ago' : ($ago < 3600 ? intdiv($ago, 60) . ' min ago' : ($ago < 86400 ? intdiv($ago, 3600) . ' h ago' : intdiv($ago, 86400) . ' days ago'));
        return date('Y-m-d H:i:s', $ts) . ' (' . $rel . ')';
    }

    private static function summary(array $r): string {
        if ((int)$r['done'] + (int)$r['failed'] === 0) {
            return $r['note'] ?? 'Nothing to hash';
        }
        $mb = round(((int)$r['bytes']) / 1048576, 1);
        $s = sprintf('hashed %d %s (%s MB) in %ds', $r['done'], (int)$r['done'] === 1 ? 'file' : 'files', $mb, (int)$r['finished'] - (int)$r['started']);
        if ((int)$r['failed'] > 0) {
            $s .= ', ' . $r['failed'] . ' unreadable';
        }
        return $s;
    }
}
