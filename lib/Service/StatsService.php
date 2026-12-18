<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

use OCA\NextSync\BackgroundJob\BackfillJob;
use OCA\NextSync\BackgroundJob\HashFileJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Accounts\IAccountManager;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;

/** Numbers for the admin dashboard. */
class StatsService {
    public function __construct(
        private IDBConnection $db,
        private HashService $hashes,
        private ActivityService $activity,
        private ChangeLogService $changes,
        private LocationStatsService $location,
        private FullCheckService $fullCheck,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
        private IAccountManager $accountManager,
        private IURLGenerator $urlGenerator,
        private IndexPriorityService $priority,
        private HashQueue $queue,
        private MediaIndexService $mediaIndex,
    ) {
    }

    public function fullCheckState(): array {
        return $this->fullCheck->state();
    }

    public function all(bool $refreshLocation = false): array {
        $counts = $this->hashes->counts();
        $byType = $this->byType();
        $dupes = $this->duplicates();
        return [
            'hashed' => $counts['hashed'],
            'failed' => $counts['failed'],
            'unverified' => $counts['unverified'],
            'pending' => $this->hashes->pendingCount(),
            // Every photo/video in users' own folders, each counted once (for the progress bar).
            'mediaTotal' => $this->hashes->countForRun(HashService::MODE_FULL),
            'photos' => $byType['photos'],
            'videos' => $byType['videos'],
            'bytes' => $byType['bytes'],
            'duplicateGroups' => $dupes['groups'],
            'duplicateExtra' => $dupes['extra'],
            'duplicateBytes' => $dupes['bytes'],
            'lastHour' => $this->hashedSince(time() - 3600),
            'lastDay' => $this->hashedSince(time() - 86400),
            // Files waiting for a fingerprint (plus any one-file jobs left from before 1.20.1).
            'uploadQueue' => $this->queue->count() + $this->queued(HashFileJob::class),
            // Library table: users whose rows are ready (others are built in the background), rows.
            'libraryUsers' => ($lt = $this->mediaIndex->stats())['users'],
            'libraryRows' => $lt['rows'],
            'backgroundJob' => $this->jobTimes(BackfillJob::class),
            'cron' => $this->cron(),
            'feed' => $this->changes->stats(),
            'exifPending' => $counts['exifPending'],
            'location' => $this->location->get($refreshLocation),
            'fullCheck' => $this->fullCheck->state(),
            'activity' => $this->activity->get(),
            'recent' => $this->recent(15),
            'topDuplicates' => $this->topDuplicates(10),
            // The per-user list is fetched separately (AdminController::users), so this status
            // call, made every few seconds, stays cheap on servers with many accounts.
            'failedFiles' => $this->hashes->failedFiles(50),
        ];
    }

    /** @return array{photos:int, videos:int, bytes:int} */
    private function byType(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('m.mimetype')
            ->selectAlias($qb->func()->count('h.fileid'), 'n')
            ->selectAlias($qb->func()->sum('f.size'), 'bytes')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->groupBy('m.mimetype');
        $out = ['photos' => 0, 'videos' => 0, 'bytes' => 0];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $key = str_starts_with((string)$row['mimetype'], 'video/') ? 'videos' : 'photos';
            $out[$key] += (int)$row['n'];
            $out['bytes'] += (int)$row['bytes'];
        }
        $result->closeCursor();
        return $out;
    }

    /** Same content stored more than once. @return array{groups:int, extra:int, bytes:int} */
    private function duplicates(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.user_id', 'h.sha1')
            ->selectAlias($qb->func()->count('h.fileid'), 'n')
            ->selectAlias($qb->func()->max('f.size'), 'size')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->neq('h.user_id', $qb->createNamedParameter('')))
            ->groupBy('h.user_id', 'h.sha1')
            ->having($qb->expr()->gt($qb->func()->count('h.fileid'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        $out = ['groups' => 0, 'extra' => 0, 'bytes' => 0];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $extra = (int)$row['n'] - 1;
            $out['groups']++;
            $out['extra'] += $extra;
            $out['bytes'] += $extra * (int)$row['size'];
        }
        $result->closeCursor();
        return $out;
    }

    /** Most-copied files, counted within each user (the same photo in two users' folders is not a duplicate). */
    private function topDuplicates(int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.user_id', 'h.sha1')
            ->selectAlias($qb->func()->count('h.fileid'), 'n')
            ->from(HashService::TABLE, 'h')
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->neq('h.user_id', $qb->createNamedParameter('')))
            ->groupBy('h.user_id', 'h.sha1')
            ->having($qb->expr()->gt($qb->func()->count('h.fileid'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->orderBy('n', 'DESC')
            ->setMaxResults($limit);
        $groups = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $groups[] = ['user' => (string)$row['user_id'], 'sha1' => (string)$row['sha1'], 'count' => (int)$row['n']];
        }
        $result->closeCursor();
        $out = [];
        foreach ($groups as $g) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('f.path', 'f.size')
                ->from(HashService::TABLE, 'h')
                ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
                ->where($qb->expr()->eq('h.user_id', $qb->createNamedParameter($g['user'])))
                ->andWhere($qb->expr()->eq('h.sha1', $qb->createNamedParameter($g['sha1'])))
                ->setMaxResults(5);
            $files = [];
            $result = $qb->executeQuery();
            while (($row = $result->fetch()) !== false) {
                $files[] = ['path' => $g['user'] . ': ' . self::displayPath((string)$row['path']), 'size' => (int)$row['size']];
            }
            $result->closeCursor();
            $out[] = $g + ['files' => $files];
        }
        return $out;
    }

    /**
     * Every account with its profile, storage and photo statistics, for the admin page's user list.
     * Location and date coverage come from the location statistics (cached separately).
     */
    public function users(): array {
        $users = $this->perUser();
        $loc = [];
        foreach (($this->location->get()['users'] ?? []) as $row) {
            $loc[(string)$row['user']] = $row;
        }
        $unreadable = $this->unreadableByUser();
        foreach ($users as &$u) {
            $l = $loc[$u['user']] ?? ['total' => 0, 'gps' => 0, 'date' => 0];
            $u['withMeta'] = (int)$l['total'];
            $u['gps'] = (int)$l['gps'];
            $u['date'] = (int)$l['date'];
            $u['unreadable'] = $unreadable[$u['user']] ?? 0;
        }
        unset($u);
        return $users;
    }

    /** @return array<string,int> user => files that couldn't be read (and still exist) */
    private function unreadableByUser(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.user_id')->selectAlias($qb->func()->count('h.fileid'), 'n')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->where($qb->expr()->eq('h.sha1', $qb->createNamedParameter('')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('h.fail_reason'),
                $qb->expr()->neq('h.fail_reason', $qb->createNamedParameter(HashService::REASON_SKIPPED)),
            ))
            ->groupBy('h.user_id');
        $out = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $out[(string)$row['user_id']] = (int)$row['n'];
        }
        $result->closeCursor();
        return $out;
    }

    private function perUser(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.user_id', 'm.mimetype')
            ->selectAlias($qb->func()->count('h.fileid'), 'n')
            ->selectAlias($qb->func()->sum('f.size'), 'bytes')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->groupBy('h.user_id', 'm.mimetype');
        $users = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $u = (string)$row['user_id'];
            $users[$u] ??= ['user' => $u, 'photos' => 0, 'videos' => 0, 'bytes' => 0, 'duplicates' => 0];
            $key = str_starts_with((string)$row['mimetype'], 'video/') ? 'videos' : 'photos';
            $users[$u][$key] += (int)$row['n'];
            $users[$u]['bytes'] += (int)$row['bytes'];
        }
        $result->closeCursor();

        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id')
            ->selectAlias($qb->func()->count('fileid'), 'n')
            ->from(HashService::TABLE)
            ->where($qb->expr()->neq('sha1', $qb->createNamedParameter('')))
            ->groupBy('user_id', 'sha1')
            ->having($qb->expr()->gt($qb->func()->count('fileid'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $u = (string)$row['user_id'];
            if ($u !== '' && isset($users[$u])) {
                $users[$u]['duplicates'] += (int)$row['n'] - 1;
            }
        }
        $result->closeCursor();

        // Every account is listed, enabled or disabled, even with nothing hashed (new, or files moved away).
        $this->userManager->callForAllUsers(function (IUser $user) use (&$users): void {
            $u = $user->getUID();
            $users[$u] ??= ['user' => $u, 'photos' => 0, 'videos' => 0, 'bytes' => 0, 'duplicates' => 0];
            $users[$u]['name'] = $user->getDisplayName();
            $users[$u]['lastLogin'] = $user->getLastLogin();
            $users[$u]['enabled'] = $user->isEnabled();
            $users[$u]['deleted'] = false;
            $users[$u] += $this->profile($user);
        });
        // Storage used: size of each user's files/ folder, as on Nextcloud's Users page.
        foreach ($this->filesSizes() as $u => $size) {
            if (isset($users[$u])) {
                $users[$u]['used'] = $size;
            }
        }
        // Index progress: how many of each user's photos/videos have a usable hash.
        $index = $this->hashes->indexByUser();
        $waiting = $this->priority->all();
        foreach ($users as $u => $row) {
            $users[$u]['indexTotal'] = $index[$u]['total'] ?? 0;
            $users[$u]['indexPending'] = $index[$u]['pending'] ?? 0;
            $users[$u]['waitingSince'] = $waiting[$u] ?? 0;
        }
        foreach ($users as $u => $row) {
            // Hashes left behind by an account that no longer exists.
            $users[$u] += ['name' => $u, 'lastLogin' => 0, 'enabled' => false, 'deleted' => $u !== '',
                'email' => '', 'organisation' => '', 'role' => '', 'groups' => [], 'quota' => null,
                'used' => $users[$u]['used'] ?? 0, 'backend' => '', 'avatar' => ''];
        }
        ksort($users, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values($users);
    }

    /** Profile details shown on the admin page, the same as Nextcloud's Users page and profile. */
    private function profile(IUser $user): array {
        $organisation = $role = '';
        try {
            $account = $this->accountManager->getAccount($user);
            $organisation = trim((string)$account->getProperty(IAccountManager::PROPERTY_ORGANISATION)->getValue());
            $role = trim((string)$account->getProperty(IAccountManager::PROPERTY_ROLE)->getValue());
        } catch (\Throwable) {
            // Profile fields are optional (and missing on old servers): show what there is.
        }
        $groups = [];
        foreach ($this->groupManager->getUserGroups($user) as $group) {
            $groups[] = $group->getDisplayName();
        }
        natcasesort($groups);
        $quota = $user->getQuota();
        $quotaBytes = ($quota === 'none' || $quota === 'default' || $quota === '') ? null : \OCP\Util::computerFileSize($quota);
        return [
            'email' => (string)$user->getEMailAddress(),
            'organisation' => $organisation,
            'role' => $role,
            'groups' => array_values($groups),
            'quota' => $quotaBytes === false ? null : $quotaBytes,
            'used' => 0,
            'backend' => $user->getBackendClassName(),
            'avatar' => $this->urlGenerator->linkToRoute('core.avatar.getAvatar', ['userId' => $user->getUID(), 'size' => 64]),
        ];
    }

    /** @return array<string,int> user => bytes in their files/ folder */
    private function filesSizes(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('s.id', 'f.size')
            ->from('filecache', 'f')
            ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->eq('f.path_hash', $qb->createNamedParameter(md5('files'))))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->like('s.id', $qb->createNamedParameter('home::%')),
                $qb->expr()->like('s.id', $qb->createNamedParameter('object::user:%')),
            ));
        $out = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $out[HashService::ownerFromStorageId((string)$row['id'])] = max(0, (int)$row['size']);
        }
        $result->closeCursor();
        return $out;
    }

    private function recent(int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('h.sha1', 'h.hashed_at', 'f.path', 'f.size', 's.id')
            ->from(HashService::TABLE, 'h')
            ->innerJoin('h', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'h.fileid'))
            ->leftJoin('f', 'storages', 's', $qb->expr()->eq('s.numeric_id', 'f.storage'))
            ->where($qb->expr()->neq('h.sha1', $qb->createNamedParameter('')))
            ->orderBy('h.hashed_at', 'DESC')
            ->addOrderBy('h.fileid', 'DESC')
            ->setMaxResults($limit);
        $out = [];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            $out[] = ['path' => self::displayPath((string)$row['path'], (string)$row['id']), 'size' => (int)$row['size'],
                'at' => (int)$row['hashed_at'], 'sha1' => (string)$row['sha1']];
        }
        $result->closeCursor();
        return $out;
    }

    private function hashedSince(int $since): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*'))->from(HashService::TABLE)
            ->where($qb->expr()->gte('hashed_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->neq('sha1', $qb->createNamedParameter('')));
        return (int)$qb->executeQuery()->fetchOne();
    }

    private function queued(string $class): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*'))->from('jobs')
            ->where($qb->expr()->eq('class', $qb->createNamedParameter($class)));
        return (int)$qb->executeQuery()->fetchOne();
    }

    /** @return array{lastRun:int, lastDuration:int} */
    private function jobTimes(string $class): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('last_run', 'execution_duration')->from('jobs')
            ->where($qb->expr()->eq('class', $qb->createNamedParameter($class)))
            ->setMaxResults(1);
        $row = $qb->executeQuery()->fetch();
        return ['lastRun' => (int)($row['last_run'] ?? 0), 'lastDuration' => (int)($row['execution_duration'] ?? 0), 'interval' => 300];
    }

    /**
     * When Nextcloud's own background-job runner last ran, and in which mode.
     * Read straight from oc_appconfig so it works whatever type core stored them as.
     * @return array{lastRun:int, mode:string}
     */
    public function cron(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('configkey', 'configvalue')->from('appconfig')
            ->where($qb->expr()->eq('appid', $qb->createNamedParameter('core')))
            ->andWhere($qb->expr()->in('configkey', $qb->createNamedParameter(['lastcron', 'backgroundjobs_mode'], IQueryBuilder::PARAM_STR_ARRAY)));
        $out = ['lastRun' => 0, 'mode' => 'ajax'];
        $result = $qb->executeQuery();
        while (($row = $result->fetch()) !== false) {
            if ($row['configkey'] === 'lastcron') {
                $out['lastRun'] = (int)$row['configvalue'];
            } else {
                $out['mode'] = (string)$row['configvalue'];
            }
        }
        $result->closeCursor();
        return $out;
    }

    /** "files/Photos/x.jpg" in admin's home storage -> "admin: Photos/x.jpg". */
    public static function displayPath(string $path, string $storageId = ''): string {
        $owner = preg_match('/^(?:home|object::user)::?(.+)$/', $storageId, $m) ? $m[1] . ': ' : '';
        return $owner . (str_starts_with($path, 'files/') ? substr($path, 6) : $path);
    }
}
