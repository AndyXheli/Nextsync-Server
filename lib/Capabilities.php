<?php

declare(strict_types=1);

namespace OCA\NextSync;

use OCP\Capabilities\ICapability;

/**
 * Shows up in /ocs/v1.php/cloud/capabilities so the phone can tell the server app is installed.
 */
class Capabilities implements ICapability {
    public function getCapabilities(): array {
        return [
            'nextsync' => [
                'hashes' => true,
                'algorithm' => 'sha1',
                'api-version' => 1,
                'check-max' => Service\HashService::CHECK_MAX,
            ],
        ];
    }
}
