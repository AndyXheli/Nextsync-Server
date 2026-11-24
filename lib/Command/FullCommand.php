<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\HashService;

/** occ nextsync:full - same as occ nextsync:hash --mode=full. */
class FullCommand extends HashCommand {
    protected function fixedMode(): ?string {
        return HashService::MODE_FULL;
    }
}
