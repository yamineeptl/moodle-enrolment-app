<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Import\ChunkWriter;

/**
 * Bulk upserts for one chunk. Both statements also guard in SQL against overwriting newer stored
 * data, so the "never overwrite with older data" rule holds even if the planner's view was stale.
 */
final class PgChunkWriter implements ChunkWriter
{
    private ?\PDOStatement $people = null;
    private ?\PDOStatement $enrolments = null;

    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function write(array $results): void
    {
        $people = [];
        $rows = [];
        foreach ($results as $r) {
            $e = $r->enrolment;
            if ($e === null) {
                continue;
            }
            // One row per person per statement (ON CONFLICT cannot hit a row twice); newest wins, first on ties.
            if (!isset($people[$e->email]) || $e->sourceUpdatedAt > $people[$e->email]['ts']) {
                $people[$e->email] = ['email' => $e->email, 'first_name' => $e->firstName, 'last_name' => $e->lastName, 'ts' => $e->sourceUpdatedAt];
            }
            $rows[] = [
                'email' => $e->email, 'course_code' => $e->courseCode, 'role' => $e->role->value,
                'starts' => $e->startsAt, 'ends' => $e->endsAt, 'status' => $e->status, 'ts' => $e->sourceUpdatedAt,
            ];
        }

        $this->people ??= $this->pdo->prepare(<<<'SQL'
INSERT INTO people (email, first_name, last_name, source_updated_at)
SELECT x.email, x.first_name, x.last_name, to_timestamp(x.ts)
FROM jsonb_to_recordset(?::jsonb) AS x(email text, first_name text, last_name text, ts bigint)
ON CONFLICT (email) DO UPDATE
   SET first_name = EXCLUDED.first_name, last_name = EXCLUDED.last_name,
       source_updated_at = EXCLUDED.source_updated_at, updated_at = now()
 WHERE EXCLUDED.source_updated_at > people.source_updated_at
   AND (people.first_name, people.last_name) IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name)
SQL);
        $this->people->execute([json_encode(array_values($people), JSON_THROW_ON_ERROR)]);

        $this->enrolments ??= $this->pdo->prepare(<<<'SQL'
INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
SELECT p.id, x.course_code, x.role, to_timestamp(x.starts), to_timestamp(x.ends), x.status, to_timestamp(x.ts)
FROM jsonb_to_recordset(?::jsonb) AS x(email text, course_code text, role text, starts bigint, ends bigint, status text, ts bigint)
JOIN people p ON p.email = x.email
ON CONFLICT (person_id, course_code) DO UPDATE
   SET role = EXCLUDED.role, starts_at = EXCLUDED.starts_at, ends_at = EXCLUDED.ends_at,
       status = EXCLUDED.status, source_updated_at = EXCLUDED.source_updated_at, updated_at = now()
 WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
SQL);
        $this->enrolments->execute([json_encode($rows, JSON_THROW_ON_ERROR)]);
    }
}