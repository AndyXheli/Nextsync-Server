<?php

declare(strict_types=1);

namespace OCA\NextSync\Service;

/** A feed request the server refuses; carries the HTTP status to answer with. */
class FeedException extends \Exception {
    public function __construct(string $message, private int $status) {
        parent::__construct($message);
    }

    public function getStatus(): int {
        return $this->status;
    }
}
