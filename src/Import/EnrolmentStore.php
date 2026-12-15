<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Read side of the database, as the planner needs it. */
interface EnrolmentStore
{
    /**
     * @param list<string> $emails normalised emails
     * @return array<string,array{person:array{first:string,last:string,ts:int},enrolments:array<string,array{role:string,starts:int,ends:int,status:string,ts:int}>}>
     */
    public function findByEmails(array $emails): array;
}