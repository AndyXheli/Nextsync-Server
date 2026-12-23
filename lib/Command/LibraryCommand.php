<?php

declare(strict_types=1);

namespace OCA\NextSync\Command;

use OCA\NextSync\Service\LibraryService;
use OCA\NextSync\Service\MediaIndexService;
use OCP\IUser;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** occ nextsync:library [user...] : build the library table now (all users, or the ones named). */
class LibraryCommand extends Command {
    public function __construct(
        private MediaIndexService $index,
        private LibraryService $library,
        private IUserManager $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('nextsync:library')
            ->setDescription('Build the library table now (normally done in the background), for all users or the ones named')
            ->addArgument('user', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'User IDs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $uids = (array)$input->getArgument('user');
        if ($uids === []) {
            $this->users->callForSeenUsers(function (IUser $u) use (&$uids): bool {
                $uids[] = $u->getUID();
                return true;
            });
        }
        $failed = 0;
        foreach ($uids as $uid) {
            if (!$this->users->userExists($uid)) {
                $output->writeln('<error>No user ' . $uid . '</error>');
                $failed++;
                continue;
            }
            $storage = $this->library->homeStorage($uid);
            if ($storage === null) {
                $output->writeln($uid . ': no home folder, skipped');
                continue;
            }
            $start = microtime(true);
            $n = $this->index->rebuild($uid, $storage);
            $output->writeln(sprintf('%s: %d photos and videos (%.1f s)', $uid, $n, microtime(true) - $start));
        }
        return $failed > 0 ? 1 : 0;
    }
}
