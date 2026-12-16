<?php

declare(strict_types=1);

namespace Tests;

/** Behaviour against a real PostgreSQL: the brief's rules, end to end. */
final class ImportRulesTest extends DbTestCase
{
    private function count(string $table): int
    {
        return (int) $this->pdo->query("SELECT count(*) FROM {$table}")->fetchColumn();
    }

    public function testDryRunAgainstEmptyDatabaseMatchesBriefAndWritesNothing(): void
    {
        $csv = self::csv(
            self::row(['email' => 'a@example.com']),                                   // 1 ok
            self::row(['email' => 'bad']),                                              // 2 invalid_email
            self::row(['email' => 'b@example.com', 'last_name' => '']),                 // 3 missing_field
            self::row(['email' => 'c@example.com', 'starts_at' => '31/12/2026']),       // 4 bad_date
            self::row(['email' => 'd@example.com', 'ends_at' => '2026-01-01T00:00:00']), // 5 ends_before_start
            self::row(['email' => 'e@example.com']),                                    // 6 ok
            self::row(['email' => 'E@example.com']),                                    // 7 duplicate (case-insensitive)
            self::row(['email' => 'e@example.com', 'source_updated_at' => '2026-01-01T00:00:00']), // 8 stale
            self::row(['email' => 'f@example.com', 'role' => 'teacher']),               // 9 conflict
            self::row(['email' => 'F@example.com', 'role' => 'assistant']),             // 10 conflict
            self::row(['email' => 'g@example.com', 'role' => 'teacher']),               // 11 ok (other course unaffected below)
            self::row(['email' => 'g@example.com', 'course_code' => 'CS102', 'role' => 'assistant']), // 12 ok: different course
        );
        $this->assertSame([
            '1:create:ok', '2:skip:invalid_email', '3:skip:missing_field', '4:skip:bad_date', '5:skip:ends_before_start',
            '6:create:ok', '7:skip:duplicate_in_file', '8:skip:stale_source',
            '9:conflict:role_conflict_in_file', '10:conflict:role_conflict_in_file',
            '11:create:ok', '12:create:ok',
        ], $this->brief($this->preview($csv)));
        $this->assertSame(0, $this->count('people'));
        $this->assertSame(0, $this->count('enrolments'));
    }

    public function testInvalidRowsTakePartInNoInFileChecks(): void
    {
        // Row 1 is invalid (bad date); row 2 is the same key and must NOT be a duplicate of it.
        $r = $this->brief($this->preview(self::csv(self::row(['starts_at' => 'x']), self::row())));
        $this->assertSame(['1:skip:bad_date', '2:create:ok'], $r);
        // A role-conflicting row that is invalid does not turn its valid sibling into a conflict.
        $r = $this->brief($this->preview(self::csv(self::row(['role' => 'teacher', 'ends_at' => '2000-01-01T00:00:00']), self::row())));
        $this->assertSame(['1:skip:ends_before_start', '2:create:ok'], $r);
    }

    public function testApplyNormalisesAndStoresUtc(): void
    {
        $this->apply(self::csv(self::row(['email' => '  Ann.LEE@Example.COM ', 'first_name' => ' ANN ', 'last_name' => 'o\'brien', 'course_code' => ' cs101 '])));
        $p = $this->pdo->query('SELECT email, first_name, last_name FROM people')->fetch();
        $this->assertSame(['email' => 'ann.lee@example.com', 'first_name' => 'Ann', 'last_name' => "O'Brien"], $p);
        $e = $this->pdo->query("SELECT course_code, to_char(starts_at AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS') s FROM enrolments")->fetch();
        $this->assertSame(['course_code' => 'CS101', 's' => '2026-03-10T20:00:00'], $e, 'Pacific/Auckland 09:00 (NZDT) is 20:00 UTC the day before');
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $csv = self::csv(self::row(), self::row(['email' => 'b@example.com', 'role' => 'teacher']), self::row(['email' => 'bad']));
        $this->apply($csv);
        $before = $this->pdo->query('SELECT md5(string_agg(e::text, \'|\' ORDER BY e.id)) FROM (SELECT * FROM enrolments) e')->fetchColumn();
        $second = $this->apply($csv);
        $this->assertSame(['1:unchanged:ok', '2:unchanged:ok', '3:skip:invalid_email'], $this->brief($second));
        $after = $this->pdo->query('SELECT md5(string_agg(e::text, \'|\' ORDER BY e.id)) FROM (SELECT * FROM enrolments) e')->fetchColumn();
        $this->assertSame($before, $after, 'rows (including updated_at) are byte-identical');
        $this->assertSame(1, $this->count('import_runs'), 'a no-op import does not even add an audit row');
    }

    public function testStoredDataIsNeverOverwrittenWithOlderData(): void
    {
        $this->apply(self::csv(self::row(['status' => 'active', 'first_name' => 'New', 'source_updated_at' => '2026-05-01T08:00:00'])));
        $r = $this->apply(self::csv(self::row(['status' => 'suspended', 'first_name' => 'Old', 'source_updated_at' => '2026-04-01T08:00:00'])));
        $this->assertSame(['1:skip:stale_source'], $this->brief($r));
        $row = $this->pdo->query('SELECT p.first_name, e.status FROM enrolments e JOIN people p ON p.id = e.person_id')->fetch();
        $this->assertSame(['first_name' => 'New', 'status' => 'active'], $row);
    }

    public function testNewerDataUpdatesAndExplainsWhatChanged(): void
    {
        $this->apply(self::csv(self::row()));
        $r = $this->preview(self::csv(self::row(['role' => 'teacher', 'status' => 'suspended', 'first_name' => 'Anna', 'source_updated_at' => '2026-03-01T08:00:00'])));
        $this->assertSame(['1:update:ok'], $this->brief($r));
        $keys = array_keys($r[0]->changes);
        sort($keys);
        $this->assertSame(['first_name', 'role', 'source_updated_at', 'status'], $keys);
        $this->assertSame(['student', 'teacher'], $r[0]->changes['role']);

        $this->apply(self::csv(self::row(['role' => 'teacher', 'status' => 'suspended', 'first_name' => 'Anna', 'source_updated_at' => '2026-03-01T08:00:00'])));
        $this->assertSame('Anna', $this->pdo->query('SELECT first_name FROM people')->fetchColumn());
    }

    public function testEqualTimestampWithDifferentContentIsAnUpdateNotStale(): void
    {
        $this->apply(self::csv(self::row()));
        $r = $this->preview(self::csv(self::row(['status' => 'suspended'])));
        $this->assertSame(['1:update:ok'], $this->brief($r));
    }

    public function testPersonNameComesFromNewestRowAcrossCourses(): void
    {
        $this->apply(self::csv(
            self::row(['first_name' => 'Newer', 'course_code' => 'A1', 'source_updated_at' => '2026-03-01T00:00:00']),
            self::row(['first_name' => 'Older', 'course_code' => 'B2', 'source_updated_at' => '2026-02-01T00:00:00']),
        ));
        $this->assertSame('Newer', $this->pdo->query('SELECT first_name FROM people')->fetchColumn());
        $again = $this->apply(self::csv(
            self::row(['first_name' => 'Newer', 'course_code' => 'A1', 'source_updated_at' => '2026-03-01T00:00:00']),
            self::row(['first_name' => 'Older', 'course_code' => 'B2', 'source_updated_at' => '2026-02-01T00:00:00']),
        ));
        $this->assertSame(['1:unchanged:ok', '2:unchanged:ok'], $this->brief($again), 'still idempotent');
    }

    public function testDryRunCannotWriteEvenIfSomethingTriesTo(): void
    {
        $this->apply(self::csv(self::row()));
        $this->preview(self::csv(self::row(['status' => 'suspended', 'source_updated_at' => '2027-01-01T00:00:00'])));
        $this->assertSame('active', $this->pdo->query('SELECT status FROM enrolments')->fetchColumn());
    }

    public function testFailedImportRollsBackCompletely(): void
    {
        // Force a database-level failure part-way through: break the table so the second chunk's insert fails.
        $rows = [];
        for ($i = 1; $i <= 1500; $i++) {
            $rows[] = self::row(['email' => "u{$i}@example.com"]);
        }
        $this->pdo->exec("CREATE OR REPLACE FUNCTION boom() RETURNS trigger AS \$\$ BEGIN IF NEW.id > 1100 THEN RAISE EXCEPTION 'boom'; END IF; RETURN NEW; END \$\$ LANGUAGE plpgsql");
        $this->pdo->exec('CREATE TRIGGER t BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION boom()');
        $this->assertThrows(\EnrolmentSync\Domain\ImportException::class, fn () => $this->apply(self::csv(...$rows)), 'nothing was changed');
        $this->pdo->exec('DROP TRIGGER t ON enrolments');
        $this->assertSame(0, $this->count('enrolments'), 'all-or-nothing');
        $this->assertSame(0, $this->count('people'));
    }

    public function testMissingSchemaDryRunWarnsApplyFailsClearly(): void
    {
        $this->pdo->exec('DROP TABLE import_runs, enrolments, people CASCADE');
        $summary = $this->service->preview($this->tmpFile(self::csv(self::row())), static function (): void {
        });
        $this->assertSame(1, $summary->actions['create']);
        $this->assertSame(1, count($summary->warnings));
        $this->assertThrows(\EnrolmentSync\Domain\ImportException::class, fn () => $this->apply(self::csv(self::row())), 'create-schema');
    }
}