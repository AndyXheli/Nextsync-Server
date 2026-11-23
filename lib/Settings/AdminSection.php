<?php

declare(strict_types=1);

namespace OCA\NextSync\Settings;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

/** "NextSync" entry in the Administration settings sidebar. */
class AdminSection implements IIconSection {
    public function __construct(
        private IL10N $l,
        private IURLGenerator $urlGenerator,
    ) {
    }

    public function getID(): string {
        return 'nextsync';
    }

    public function getName(): string {
        return $this->l->t('NextSync');
    }

    public function getPriority(): int {
        return 80;
    }

    public function getIcon(): string {
        return $this->urlGenerator->imagePath('nextsync', 'app-dark.svg');
    }
}
