<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/**
 * Validates and normalises one CSV record (header-keyed).
 * Every problem is collected into the message; the reason code is the highest-precedence one:
 * invalid_email > missing_field > bad_date > ends_before_start (the order used in the brief).
 */
final class RowValidator
{
    public const REQUIRED = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];
    public const STATUSES = ['active', 'suspended'];

    /** @param array<string,string> $rec */
    public function validate(array $rec): ValidationOutcome
    {
        /** @var list<array{0:Reason,1:string}> $problems */
        $problems = [];
        $v = static fn (string $k): string => Text::trim((string) ($rec[$k] ?? ''));

        foreach (self::REQUIRED as $field) {
            if ($v($field) === '') {
                $problems[] = [Reason::MissingField, "missing value for {$field}"];
            }
        }

        $email = Text::email($v('email'));
        if ($email !== '' && !Text::isValidEmail($email)) {
            $problems[] = [Reason::InvalidEmail, 'invalid email address "' . $v('email') . '"'];
        }

        $first = Text::name($v('first_name'));
        $last = Text::name($v('last_name'));
        $course = Text::course($v('course_code'));

        $role = null;
        if ($v('role') !== '') {
            $role = Role::tryFrom(mb_strtolower($v('role')));
            if ($role === null) {
                $problems[] = [Reason::MissingField, 'invalid role "' . $v('role') . '" (expected student, teacher or assistant)'];
            }
        }
        $status = mb_strtolower($v('status'));
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            $problems[] = [Reason::MissingField, 'invalid status "' . $v('status') . '" (expected active or suspended)'];
        }

        $times = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            if ($v($field) === '') {
                continue;
            }
            $t = LocalTime::parse($v($field));
            if ($t === null) {
                $problems[] = [Reason::BadDate, "bad date in {$field}: \"{$v($field)}\""];
            } else {
                $times[$field] = $t;
            }
        }
        if (isset($times['starts_at'], $times['ends_at']) && $times['ends_at'] < $times['starts_at']) {
            $problems[] = [Reason::EndsBeforeStart, 'ends_at is before starts_at'];
        }

        if ($problems !== []) {
            $precedence = [Reason::InvalidEmail, Reason::MissingField, Reason::BadDate, Reason::EndsBeforeStart];
            $reason = null;
            foreach ($precedence as $candidate) {
                foreach ($problems as [$r]) {
                    if ($r === $candidate) {
                        $reason = $candidate;
                        break 2;
                    }
                }
            }
            return new ValidationOutcome(null, $reason, implode('; ', array_column($problems, 1)));
        }

        return new ValidationOutcome(
            new Enrolment($email, $first, $last, $course, $role, $times['starts_at'], $times['ends_at'], $status, $times['source_updated_at']),
            null,
            ''
        );
    }
}