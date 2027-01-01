<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\VideoTranscodeService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ nextsync:videos - makes the smaller copies of 4K videos one after another, without the
 * 5-minute gaps of the background job. Run it once to catch up, or from cron like the preview
 * generator (a run that finds another one still going stops at once):
 *   * /10 * * * * php -f /var/www/nextcloud/occ nextsync:videos
 */
class VideosCommand extends Command {
    public function __construct(private VideoTranscodeService $videos) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('nextsync:videos')
            ->setDescription('Make the smaller copies of 4K videos now, one after another')
            ->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'Stop after this many minutes (default: when all are done)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        if (!$this->videos->available()) {
            $output->writeln('Video conversion is off or ffmpeg is missing (Administration → NextSync → Video playback).');
            return 1;
        }
        if ($this->videos->preparingElsewhere()) {
            $output->writeln('Already running (background job or another nextsync:videos).');
            return 0;
        }
        $minutes = (int)($input->getOption('minutes') ?? 0);
        $before = $this->videos->copyCount();
        $started = time();
        $output->writeln('Making copies of 4K videos' . ($minutes > 0 ? " for up to $minutes minutes" : ' until all are done (or the space is full)') . '…');
        $this->videos->prepare($minutes > 0 ? $minutes * 60 : 10 * 365 * 86400, true);
        $made = $this->videos->copyCount() - $before;
        $output->writeln(sprintf('Done: %d new cop%s in %d min, %d in all.', max(0, $made), $made === 1 ? 'y' : 'ies',
            intdiv(time() - $started, 60), $this->videos->copyCount()));
        return 0;
    }
}
