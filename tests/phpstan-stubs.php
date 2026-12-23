<?php

// Classes NextSync uses that aren't in Nextcloud's public API package (nextcloud/ocp), so PHPStan
// knows them. Only read by PHPStan; never loaded by Nextcloud.

namespace {
    class OC {
        public static string $SERVERROOT = '';
    }
}

namespace OCA\Files_Trashbin\Events {
    class NodeRestoredEvent extends \OCP\EventDispatcher\Event {
        public function getSource(): \OCP\Files\Node {
        }

        public function getTarget(): \OCP\Files\Node {
        }
    }
}
