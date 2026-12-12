<?php

declare(strict_types=1);

namespace OCA\NextSync\Migration;

use Closure;
use OCA\NextSync\Service\PhotosAlbumService;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Psr\Log\LoggerInterface;

/**
 * 1.19.0-beta.3: albums are the Photos app's albums. Albums made in NextSync before (1.19.0-beta.1
 * and beta.2) move into the Photos app once, with their photos, shares and public link (same
 * link). Servers without the Photos app keep NextSync's own albums.
 */
class Version11903Date20261212000000 extends SimpleMigrationStep {
    public function __construct(
        private PhotosAlbumService $photos,
        private LoggerInterface $logger,
    ) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        try {
            $moved = $this->photos->importNextSyncAlbums();
            if ($moved > 0) {
                $output->info('NextSync: moved ' . $moved . ' album(s) into the Photos app');
            }
        } catch (\Throwable $e) {
            // Leave them in NextSync; they still show and work there.
            $this->logger->warning('NextSync: could not move albums into the Photos app: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
