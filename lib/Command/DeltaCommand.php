<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\HashService;

/** occ nextsync:delta - same as occ nextsync:hash --mode=delta. */
class DeltaCommand extends HashCommand {
    protected function fixedMode(): ?string {
        return HashService::MODE_DELTA;
    }
}
