<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Enrolment;
use EnrolmentSync\Domain\Reason;

final class RowResult
{
    /**
     * @param array<string,array{0:mixed,1:mixed}> $changes field => [stored, incoming] for create/update rows
     * @param array<string,string>|null $raw original CSV values, kept only for rows that need fixing
     * @param Enrolment|null $enrolment the record to write (create/update only)
     */
    public function __construct(
        public readonly int $line,
        public readonly Action $action,
        public readonly Reason $reason,
        public readonly string $message = '',
        public readonly string $email = '',
        public readonly string $course = '',
        public readonly string $role = '',
        public readonly array $changes = [],
        public readonly ?array $raw = null,
        public readonly ?Enrolment $enrolment = null,
    ) {
    }

    /** The exact public shape used by `--format=json`. */
    public function brief(): array
    {
        return ['line' => $this->line, 'action' => $this->action->value, 'reason' => $this->reason->value];
    }

    /** Full detail used by the preview store / API. */
    public function detail(): array
    {
        $d = $this->brief();
        $d['message'] = $this->message;
        $d['email'] = $this->email;
        $d['course'] = $this->course;
        $d['role'] = $this->role;
        $d['changes'] = (object) $this->changes;
        if ($this->raw !== null) {
            $d['raw'] = $this->raw;
        }
        return $d;
    }
}