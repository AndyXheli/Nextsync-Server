<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\HashService;

/** occ nextsync:full */
class FullCommand extends HashCommand {
    protected function mode(): string {
        return HashService::MODE_FULL;
    }
}
