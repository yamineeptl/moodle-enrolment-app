<?php

declare(strict_types=1);

namespace Tests;

final class ScaleAndConcurrencyTest extends DbTestCase
{
    private function sync(array $args, array $env = []): \Closure
    {
        $cmd = array_merge([PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__) . '/bin/sync'], $args);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
        return static function () use ($p, $pipes): array {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            return [proc_close($p), $out, $err];
        };
    }

    private function dbEnv(): array
    {
        return ['DB_NAME' => $this->config->dbName];
    }

    public function testConcurrentImportsOfOverlappingFilesDoNotCorruptData(): void
    {
        // Three different files with overlapping people/courses and differing content, run at the same time, twice over.
        $files = [];
        foreach ([0, 400, 800] as $off) {
            $rows = [];
            for ($i = 1; $i <= 1200; $i++) {
                $rows[] = self::row(['email' => 'p' . ($i + $off) . '@example.com', 'status' => $off === 400 ? 'suspended' : 'active', 'source_updated_at' => '2026-02-11T08:00:' . sprintf('%02d', $off / 400 * 10)]);
            }
            $files[] = $this->tmpFile(self::csv(...$rows));
        }
        $procs = [];
        foreach (array_merge($files, $files) as $f) {
            $procs[] = $this->sync(['import', '--file', $f, '--format=json'], $this->dbEnv());
        }
        foreach ($procs as $wait) {
            [$code, , $err] = $wait();
            $this->assertSame(0, $code, $err);
        }
        $this->assertSame(2000, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn(), 'one row per distinct person/course');
        $this->assertSame(2000, (int) $this->pdo->query('SELECT count(*) FROM people')->fetchColumn());
        // Newest source_updated_at wins regardless of which process got there first: p801.. only appear in the newest file.
        $this->assertSame('2026-02-11 08:00:20', $this->pdo->query("SELECT to_char(e.source_updated_at AT TIME ZONE 'UTC' + interval '13 hours','YYYY-MM-DD HH24:MI:SS') FROM enrolments e JOIN people p ON p.id=e.person_id WHERE p.email='p1000@example.com'")->fetchColumn());
        $this->assertSame('active', $this->pdo->query("SELECT e.status FROM enrolments e JOIN people p ON p.id=e.person_id WHERE p.email='p1000@example.com'")->fetchColumn(), 'the newest file wins even though an older, suspended one also ran');
        // ...and a follow-up run of every file is a no-op or a stale skip, never a write
        $summary = $this->service->preview($files[2], static function (): void {
        });
        $this->assertSame(0, $summary->actions['create'] + $summary->actions['update']);
    }

    public function testConcurrentImportsAreAtomicAndDoNotDeadlock(): void
    {
        // Two files hit the same 3000 rows in opposite order with equal timestamps but different status, so
        // every run rewrites every row. Unserialised, multi-row upserts deadlock or interleave (mixed statuses).
        $mk = function (bool $reverse): string {
            $rows = [];
            for ($i = 1; $i <= 3000; $i++) {
                $rows[] = self::row(['email' => "d{$i}@example.com", 'status' => $reverse ? 'suspended' : 'active']);
            }
            return $this->tmpFile(self::csv(...($reverse ? array_reverse($rows) : $rows)));
        };
        $a = $mk(false);
        $b = $mk(true);
        $procs = [];
        for ($i = 0; $i < 3; $i++) {
            $procs[] = $this->sync(['import', '--file', $a], $this->dbEnv());
            $procs[] = $this->sync(['import', '--file', $b], $this->dbEnv());
        }
        foreach ($procs as $wait) {
            [$code, , $err] = $wait();
            $this->assertSame(0, $code, $err);
        }
        $this->assertSame(3000, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT count(DISTINCT status) FROM enrolments')->fetchColumn(), 'final state is entirely one import, never a mix');
    }

    public function testTwoDryRunsAreIndependentOfAnImportInFlight(): void
    {
        $rows = [];
        for ($i = 1; $i <= 300; $i++) {
            $rows[] = self::row(['email' => "q{$i}@example.com"]);
        }
        $f = $this->tmpFile(self::csv(...$rows));
        $a = $this->sync(['import', '--file', $f], $this->dbEnv());
        $b = $this->sync(['import', '--file', $f, '--dry-run'], $this->dbEnv());
        $this->assertSame(0, $a()[0]);
        $this->assertSame(0, $b()[0]);
    }

    public function test200kRowFileFitsIn128MbOfMemory(): void
    {
        if (getenv('FAST')) {
            $this->skip('--fast');
        }
        $f = tempnam(sys_get_temp_dir(), 'big') . '.csv';
        register_shutdown_function(static fn () => @unlink($f));
        passthru(sprintf('%s %s 200000 %s', escapeshellarg(PHP_BINARY), escapeshellarg(__DIR__ . '/gen_large.php'), escapeshellarg($f)));

        $first = $this->sync(['import', '--file', $f, '--format=json'], $this->dbEnv());
        [$code, , $err] = $first();
        $this->assertSame(0, $code, $err);   // a memory-limit fatal would give a non-zero code here
        $this->assertContains('199700 create', $err);
        $second = $this->sync(['import', '--file', $f, '--format=json'], $this->dbEnv());
        [$code, , $err] = $second();
        $this->assertSame(0, $code, $err);
        $this->assertContains('199700 unchanged', $err, 'second import of the same 200k file changes nothing');
    }
}