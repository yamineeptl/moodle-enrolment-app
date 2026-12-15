<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final class ValidationOutcome
{
    public function __construct(
        public readonly ?Enrolment $enrolment,
        public readonly ?Reason $reason,
        public readonly string $message,
    ) {
    }
}