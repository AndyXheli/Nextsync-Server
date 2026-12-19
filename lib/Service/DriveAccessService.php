<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Who gets the Drive tab in the NextSync phone apps (files, sharing, documents):
 *  - "off" (default): nobody; everyone has Photos only.
 *  - "all": every user.
 *  - "groups": members of the chosen groups.
 * Set on the admin page (Server setup → Drive). This only decides what the phone apps show:
 * users can already reach their own files through WebDAV and the web interface.
 */
class DriveAccessService {
    public function __construct(
        private IAppConfig $appConfig,
        private IGroupManager $groups,
        private IUserSession $session,
    ) {
    }

    /** @return array{mode: string, groups: list<string>, available: list<array{id: string, name: string}>} */
    public function get(): array {
        $mode = $this->appConfig->getValueString('nextsync', 'drive_mode', 'off');
        if (!in_array($mode, ['off', 'all', 'groups'], true)) {
            $mode = 'off';
        }
        $available = [];
        foreach ($this->groups->search('') as $group) {
            $available[] = ['id' => $group->getGID(), 'name' => $group->getDisplayName()];
        }
        usort($available, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['mode' => $mode, 'groups' => $this->chosenGroups(), 'available' => $available];
    }

    /**
     * @param list<string> $groups
     * @throws \InvalidArgumentException
     */
    public function set(string $mode, array $groups = []): void {
        if (!in_array($mode, ['off', 'all', 'groups'], true)) {
            throw new \InvalidArgumentException('Unknown setting: ' . $mode);
        }
        $groups = array_values(array_unique(array_filter(array_map('strval', $groups),
            fn ($id) => $id !== '' && $this->groups->groupExists($id))));
        if ($mode === 'groups' && $groups === []) {
            throw new \InvalidArgumentException('Pick at least one group.');
        }
        $this->appConfig->setValueString('nextsync', 'drive_mode', $mode);
        $this->appConfig->setValueString('nextsync', 'drive_groups', json_encode($groups));
    }

    /** Whether the signed-in user gets the Drive tab. */
    public function enabledForCurrentUser(): bool {
        $mode = $this->appConfig->getValueString('nextsync', 'drive_mode', 'off');
        if ($mode === 'all') {
            return true;
        }
        if ($mode !== 'groups') {
            return false;
        }
        $user = $this->session->getUser();
        if ($user === null) {
            return false;
        }
        foreach ($this->chosenGroups() as $gid) {
            if ($this->groups->isInGroup($user->getUID(), $gid)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private function chosenGroups(): array {
        $list = json_decode($this->appConfig->getValueString('nextsync', 'drive_groups', '[]'), true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
