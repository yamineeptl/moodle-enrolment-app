<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Config;
use EnrolmentSync\Db\Connection;
use EnrolmentSync\Db\PgChunkWriter;
use EnrolmentSync\Db\PgStore;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Domain\ImportException;

/** The single entry point used by the CLI, the HTTP API and the MCP server. */
final class ImportService
{
    private const LOCK_KEY = 7243981;

    public function __construct(private readonly Config $config)
    {
    }

    public function createSchema(): void
    {
        $pdo = Connection::open($this->config);
        try {
            Schema::create($pdo);
        } catch (\PDOException $e) {
            throw new ImportException('database_error', 'Could not create the schema: ' . $e->getMessage(), 500, $e);
        }
    }

    /**
     * Classify every row without writing anything (runs in a READ ONLY transaction).
     * @param callable(RowResult):void $sink
     */
    public function preview(string $path, callable $sink): Summary
    {
        $pdo = Connection::open($this->config);
        $warning = null;
        try {
            $pdo->beginTransaction();
            $pdo->exec('SET TRANSACTION READ ONLY');
            if (!Schema::exists($pdo)) {
                $warning = 'Database schema not found; treating the database as empty. Run "create-schema" before importing.';
            }
            $summary = (new ImportPlanner(new PgStore($pdo, true)))->run($path, $sink);
        } catch (\PDOException $e) {
            throw $this->wrap($e);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        if ($warning !== null) {
            $summary->warnings[] = $warning;
        }
        return $summary;
    }

    /**
     * Apply the import in one transaction, serialised against other imports by an advisory lock.
     * Classification is recomputed inside the lock, so a stale preview can never cause a bad write.
     * @param callable(RowResult):void $sink
     */
    public function apply(string $path, callable $sink): Summary
    {
        $pdo = Connection::open($this->config);
        try {
            $pdo->beginTransaction();
            $pdo->exec('SET LOCAL lock_timeout = ' . (int) $this->config->lockTimeoutMs);
            $pdo->exec('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
            $summary = (new ImportPlanner(new PgStore($pdo), chunkSize: 1000))->run($path, $sink, new PgChunkWriter($pdo));

            // Audit trail of imports that changed data. A no-op re-import writes nothing at all.
            if ($summary->actions['create'] + $summary->actions['update'] > 0) {
                $stmt = $pdo->prepare('INSERT INTO import_runs (file_sha256, created, updated, unchanged, skipped, conflicts) VALUES (?,?,?,?,?,?)');
                $stmt->execute([
                    hash_file('sha256', $path),
                    $summary->actions['create'], $summary->actions['update'], $summary->actions['unchanged'],
                    $summary->actions['skip'], $summary->actions['conflict'],
                ]);
            }
            $pdo->commit();
            return $summary;
        } catch (\PDOException $e) {
            throw $this->wrap($e);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack(); // any failure leaves the database exactly as it was
            }
        }
    }

    private function wrap(\PDOException $e): ImportException
    {
        $state = (string) $e->getCode();
        return match ($state) {
            '55P03' => new ImportException('import_in_progress', 'Another import is still running and did not finish within the lock timeout. Nothing was changed; try again shortly.', 409, $e),
            '42P01' => new ImportException('schema_missing', 'The database schema does not exist. Run "php bin/sync create-schema" first.', 500, $e),
            default => new ImportException('database_error', 'Database error (nothing was changed): ' . $e->getMessage(), 500, $e),
        };
    }
}