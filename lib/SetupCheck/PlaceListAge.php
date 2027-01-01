<?php

declare(strict_types=1);

namespace OCA\NextSync\SetupCheck;

use OCA\NextSync\Service\PlaceListService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/** Administration → Overview: warns when NextSync's place list is old or failed to update itself. */
class PlaceListAge implements ISetupCheck {
    public function __construct(
        private PlaceListService $places,
        private IL10N $l,
        private IURLGenerator $urls,
    ) {
    }

    public function getCategory(): string {
        return 'system';
    }

    public function getName(): string {
        return $this->l->t('NextSync place list');
    }

    public function run(): SetupResult {
        $p = $this->places->info();
        $link = $this->urls->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'nextsync']);
        if ($p['auto'] && $p['autoError'] !== '') {
            return SetupResult::warning($this->l->t('The NextSync place list couldn\'t update itself: %s. Use "Update place list" on the NextSync admin page.', [$p['autoError']]), $link);
        }
        if ($p['stale']) {
            return SetupResult::warning($this->l->t('The NextSync place list is %d months old. Update it with "Update place list" on the NextSync admin page, or turn on automatic updates there.', [intdiv((int)$p['ageDays'], 30)]), $link);
        }
        return SetupResult::success($this->l->t('Place list from %s.', [date('Y-m-d', (int)$p['built'])]));
    }
}
