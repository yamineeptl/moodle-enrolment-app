<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Enrolment;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\RowValidator;

/**
 * The shared import core. Classifies every row (create/update/unchanged/skip/conflict) and, when a
 * ChunkWriter is supplied, persists the create/update rows. Used unchanged by CLI, API and MCP.
 *
 * Memory is constant in the number of rows except for one small int per distinct (email, course)
 * pair, which in-file duplicate / role-conflict detection needs:
 *   pass 1  streams the file and records, per (email, course): first source_updated_at, first role,
 *           the set of roles seen, and the first line number;
 *   pass 2  streams again, emits results in file order, batches DB lookups in chunks.
 */
final class ImportPlanner
{
    // Packed per-key state: bits 0-2 role mask, bits 3-4 first role, bit 5 "winner already emitted",
    // bits 6+ first source_updated_at (arithmetic shift keeps negatives intact).
    private const SEEN = 32;

    public function __construct(
        private readonly EnrolmentStore $store,
        private readonly RowValidator $validator = new RowValidator(),
        private readonly int $chunkSize = 1000,
    ) {
    }

    /** @param callable(RowResult):void $sink receives every result in file order */
    public function run(string $path, callable $sink, ?ChunkWriter $writer = null): Summary
    {
        [$groups, $firstLine] = $this->scan($path);
        $summary = new Summary();

        /** @var list<RowResult|array{0:CsvRow,1:Enrolment}> $slots */
        $slots = [];
        $pending = 0;
        $flush = function () use (&$slots, &$pending, $sink, $writer, $summary): void {
            $results = $this->resolve($slots, $pending);
            $toWrite = array_values(array_filter(
                $results,
                static fn (RowResult $r): bool => $r->action === Action::Create || $r->action === Action::Update
            ));
            if ($writer !== null && $toWrite !== []) {
                $writer->write($toWrite);
            }
            foreach ($results as $r) {
                $summary->add($r);
                $sink($r);
            }
            $slots = [];
            $pending = 0;
        };

        foreach ((new CsvReader($path))->rows() as $row) {
            $slot = $this->prefilter($row, $groups, $firstLine);
            $slots[] = $slot;
            if (!$slot instanceof RowResult) {
                $pending++;
            }
            if (count($slots) >= $this->chunkSize) {
                $flush();
            }
        }
        $flush();

        return $summary;
    }

    /**
     * Pass 1.
     * @return array{0:array<string,int>,1:array<string,int>}
     */
    private function scan(string $path): array
    {
        $groups = [];
        $firstLine = [];
        foreach ((new CsvReader($path))->rows() as $row) {
            if ($row->error !== null) {
                continue;
            }
            $e = $this->validator->validate($row->fields)->enrolment;
            if ($e === null) {
                continue;
            }
            $key = md5($e->email . "\0" . $e->courseCode, true);
            $ri = $e->role->index();
            if (!isset($groups[$key])) {
                $groups[$key] = ($e->sourceUpdatedAt << 6) | ($ri << 3) | (1 << $ri);
                $firstLine[$key] = $row->line;
            } else {
                $groups[$key] |= (1 << $ri);
            }
        }
        return [$groups, $firstLine];
    }

    /**
     * Everything decidable from the file alone. Returns a final RowResult, or [row, enrolment] when
     * the database must be consulted.
     *
     * @param array<string,int> $groups
     * @param array<string,int> $firstLine
     * @return RowResult|array{0:CsvRow,1:Enrolment}
     */
    private function prefilter(CsvRow $row, array &$groups, array $firstLine): RowResult|array
    {
        if ($row->error !== null) {
            return new RowResult($row->line, Action::Skip, Reason::MissingField, $row->error, trim($row->fields['email'] ?? ''), trim($row->fields['course_code'] ?? ''), '', [], $row->fields);
        }
        $out = $this->validator->validate($row->fields);
        $e = $out->enrolment;
        if ($e === null) {
            return new RowResult(
                $row->line,
                Action::Skip,
                $out->reason ?? Reason::MissingField,
                $out->message,
                trim($row->fields['email'] ?? ''),
                trim($row->fields['course_code'] ?? ''),
                trim($row->fields['role'] ?? ''),
                [],
                $row->fields
            );
        }

        $key = md5($e->email . "\0" . $e->courseCode, true);
        $state = $groups[$key];
        $mask = $state & 7;

        if (($mask & ($mask - 1)) !== 0) {
            $roles = [];
            foreach ([0, 1, 2] as $i) {
                if ($mask & (1 << $i)) {
                    $roles[] = Role::fromIndex($i)->value;
                }
            }
            return new RowResult($row->line, Action::Conflict, Reason::RoleConflictInFile, 'same email and course appear in this file with different roles (' . implode(', ', $roles) . '); fix the file', $e->email, $e->courseCode, $e->role->value, [], $row->fields);
        }

        if ($state & self::SEEN) {
            $firstTs = $state >> 6;
            $stale = $e->sourceUpdatedAt < $firstTs;
            return new RowResult(
                $row->line,
                Action::Skip,
                $stale ? Reason::StaleSource : Reason::DuplicateInFile,
                sprintf('%s line %d (same email, course and role); first occurrence wins', $stale ? 'older than' : 'duplicate of', $firstLine[$key]),
                $e->email,
                $e->courseCode,
                $e->role->value,
                [],
                $row->fields
            );
        }

        $groups[$key] = $state | self::SEEN;
        return [$row, $e];
    }

    /**
     * Pass 2, per chunk: one DB round trip for all pending rows, then classify them.
     *
     * @param list<RowResult|array{0:CsvRow,1:Enrolment}> $slots
     * @return list<RowResult>
     */
    private function resolve(array $slots, int $pending): array
    {
        $stored = [];
        if ($pending > 0) {
            $emails = [];
            foreach ($slots as $s) {
                if (!$s instanceof RowResult) {
                    $emails[$s[1]->email] = true;
                }
            }
            $stored = $this->store->findByEmails(array_keys($emails));
        }

        $results = [];
        foreach ($slots as $s) {
            if ($s instanceof RowResult) {
                $results[] = $s;
                continue;
            }
            [$row, $e] = $s;
            $person = $stored[$e->email]['person'] ?? null;
            $existing = $stored[$e->email]['enrolments'][$e->courseCode] ?? null;
            [$action, $reason, $message, $changes] = DiffClassifier::classify($e, $person, $existing);
            $results[] = new RowResult(
                $row->line,
                $action,
                $reason,
                $message,
                $e->email,
                $e->courseCode,
                $e->role->value,
                $changes,
                $action === Action::Skip ? $row->fields : null,
                $e,
            );
        }
        return $results;
    }
}