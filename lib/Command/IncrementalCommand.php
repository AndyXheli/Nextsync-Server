<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\HashService;

/** occ nextsync:incremental - same as occ nextsync:hash --mode=incremental. */
class IncrementalCommand extends HashCommand {
    protected function fixedMode(): ?string {
        return HashService::MODE_INCREMENTAL;
    }
}
