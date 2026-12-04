<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Domain / validation error. Carries a list of human-readable problems so the
 * HTTP layer can return a 422 with every issue at once.
 */
final class DrawException extends \RuntimeException
{
    /** @param string[] $errors */
    public function __construct(
        string $message,
        public readonly array $errors = []
    ) {
        parent::__construct($message);
    }
}
