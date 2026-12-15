<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/** A validated, normalised enrolment. All timestamps are UTC epoch seconds. */
final class Enrolment
{
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $courseCode,
        public readonly Role $role,
        public readonly int $startsAt,
        public readonly int $endsAt,
        public readonly string $status,
        public readonly int $sourceUpdatedAt,
    ) {
    }
}