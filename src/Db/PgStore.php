<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Import\EnrolmentStore;

final class PgStore implements EnrolmentStore
{
    private ?\PDOStatement $stmt = null;

    /** @param bool $treatMissingSchemaAsEmpty dry-runs against a brand-new database */
    public function __construct(private readonly \PDO $pdo, private readonly bool $treatMissingSchemaAsEmpty = false)
    {
    }

    public function findByEmails(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        if ($this->treatMissingSchemaAsEmpty && !Schema::exists($this->pdo)) {
            return [];
        }
        $this->stmt ??= $this->pdo->prepare(<<<'SQL'
SELECT p.email, p.first_name, p.last_name,
       EXTRACT(EPOCH FROM p.source_updated_at)::bigint AS p_ts,
       e.course_code, e.role, e.status,
       EXTRACT(EPOCH FROM e.starts_at)::bigint AS starts,
       EXTRACT(EPOCH FROM e.ends_at)::bigint AS ends,
       EXTRACT(EPOCH FROM e.source_updated_at)::bigint AS e_ts
FROM people p
LEFT JOIN enrolments e ON e.person_id = p.id
WHERE p.email IN (SELECT jsonb_array_elements_text(?::jsonb))
SQL);
        $this->stmt->execute([json_encode($emails, JSON_THROW_ON_ERROR)]);

        $out = [];
        while ($r = $this->stmt->fetch()) {
            $em = $r['email'];
            $out[$em]['person'] ??= ['first' => $r['first_name'], 'last' => $r['last_name'], 'ts' => (int) $r['p_ts']];
            $out[$em]['enrolments'] ??= [];
            if ($r['course_code'] !== null) {
                $out[$em]['enrolments'][$r['course_code']] = [
                    'role' => $r['role'],
                    'starts' => (int) $r['starts'],
                    'ends' => (int) $r['ends'],
                    'status' => $r['status'],
                    'ts' => (int) $r['e_ts'],
                ];
            }
        }
        return $out;
    }
}