<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Config;
use EnrolmentSync\Db\Connection;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\RowResult;

/**
 * Runs against a dedicated database (TEST_DB_NAME, default "sync_test") that is created on demand and
 * wiped before every test, so the development database is never touched.
 */
abstract class DbTestCase extends TestCase
{
    protected Config $config;
    protected \PDO $pdo;
    protected ImportService $service;

    public function setUp(): void
    {
        $base = Config::fromEnv();
        $name = getenv('TEST_DB_NAME') ?: 'sync_test';
        try {
            $admin = Connection::open($base->withDatabase('postgres'));
        } catch (\Throwable $e) {
            $this->skip('PostgreSQL not reachable: ' . $e->getMessage());
        }
        if (!$admin->query("SELECT 1 FROM pg_database WHERE datname = " . $admin->quote($name))->fetchColumn()) {
            $admin->exec('CREATE DATABASE ' . preg_replace('/\W/', '', $name));
        }
        $this->config = $base->withDatabase($name);
        $this->pdo = Connection::open($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS import_runs, enrolments, people CASCADE');
        Schema::create($this->pdo);
        $this->service = new ImportService($this->config);
    }

    /** @return list<RowResult> */
    protected function preview(string $csv): array
    {
        $out = [];
        $this->service->preview($this->tmpFile($csv), static function (RowResult $r) use (&$out): void {
            $out[] = $r;
        });
        return $out;
    }

    /** @return list<RowResult> */
    protected function apply(string $csv): array
    {
        $out = [];
        $this->service->apply($this->tmpFile($csv), static function (RowResult $r) use (&$out): void {
            $out[] = $r;
        });
        return $out;
    }

    /** @param list<RowResult> $rs @return list<string> "line:action:reason" */
    protected function brief(array $rs): array
    {
        return array_map(static fn (RowResult $r): string => "{$r->line}:{$r->action->value}:{$r->reason->value}", $rs);
    }

    protected static function csv(string ...$rows): string
    {
        return "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\r\n" . implode("\r\n", $rows) . "\r\n";
    }

    /** A valid row; override fields by name. */
    protected static function row(array $o = []): string
    {
        $d = ['email' => 'a@example.com', 'first_name' => 'Ann', 'last_name' => 'Lee', 'course_code' => 'CS101', 'role' => 'student',
              'starts_at' => '2026-03-11T09:00:00', 'ends_at' => '2026-11-11T17:00:00', 'status' => 'active', 'source_updated_at' => '2026-02-11T08:00:00'];
        return implode(',', array_values(array_merge($d, $o)));
    }
}