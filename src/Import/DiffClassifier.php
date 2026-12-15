<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Enrolment;
use EnrolmentSync\Domain\LocalTime;
use EnrolmentSync\Domain\Reason;

/** Pure comparison of one incoming enrolment against what is stored. */
final class DiffClassifier
{
    /**
     * @param array{first:string,last:string,ts:int}|null $person
     * @param array{role:string,starts:int,ends:int,status:string,ts:int}|null $stored
     * @return array{0:Action,1:Reason,2:string,3:array<string,array{0:mixed,1:mixed}>}
     */
    public static function classify(Enrolment $e, ?array $person, ?array $stored): array
    {
        if ($stored !== null && $e->sourceUpdatedAt < $stored['ts']) {
            return [
                Action::Skip,
                Reason::StaleSource,
                sprintf(
                    'stored record is newer (stored %s, file %s); keeping stored data',
                    LocalTime::formatUtc($stored['ts']),
                    LocalTime::formatUtc($e->sourceUpdatedAt)
                ),
                [],
            ];
        }

        $changes = [];
        // The person's name is only replaced by strictly newer data.
        if ($person !== null && $e->sourceUpdatedAt > $person['ts']) {
            if ($person['first'] !== $e->firstName) {
                $changes['first_name'] = [$person['first'], $e->firstName];
            }
            if ($person['last'] !== $e->lastName) {
                $changes['last_name'] = [$person['last'], $e->lastName];
            }
        }

        if ($stored === null) {
            return [Action::Create, Reason::Ok, '', $changes];
        }

        $pairs = [
            'role' => [$stored['role'], $e->role->value],
            'starts_at' => [LocalTime::formatUtc($stored['starts']), LocalTime::formatUtc($e->startsAt)],
            'ends_at' => [LocalTime::formatUtc($stored['ends']), LocalTime::formatUtc($e->endsAt)],
            'status' => [$stored['status'], $e->status],
            'source_updated_at' => [LocalTime::formatUtc($stored['ts']), LocalTime::formatUtc($e->sourceUpdatedAt)],
        ];
        foreach ($pairs as $field => $pair) {
            if ($pair[0] !== $pair[1]) {
                $changes[$field] = $pair;
            }
        }

        return $changes === []
            ? [Action::Unchanged, Reason::Ok, '', []]
            : [Action::Update, Reason::Ok, '', $changes];
    }
}