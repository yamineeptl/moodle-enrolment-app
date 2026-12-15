<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/** A failure that stops the whole import (file-level / infrastructure), with a user-facing message. */
final class ImportException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 400,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}