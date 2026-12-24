<?php

declare(strict_types=1);

namespace OCA\NextSync\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

/** Admin-only settings page. Nextcloud shows admin settings to administrators only. */
class Admin implements ISettings {
    public function getForm(): TemplateResponse {
        Util::addScript('nextsync', 'world');
        Util::addScript('nextsync', 'phone-apps');
        Util::addScript('nextsync', 'admin');
        Util::addStyle('nextsync', 'admin');
        return new TemplateResponse('nextsync', 'admin', [], '');
    }

    public function getSection(): string {
        return 'nextsync';
    }

    public function getPriority(): int {
        return 10;
    }
}
