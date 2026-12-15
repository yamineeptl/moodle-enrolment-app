<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\Config;
use EnrolmentSync\Domain\ImportEx   ception;

final class Connection
{
    public static function open(Config $c): \PDO
    {
        if (!extension_loaded('pdo_pgsql')) {
            throw new ImportException('db_unavailable', 'The pdo_pgsql PHP extension is not installed.', 500);
        }
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $c->dbHost, $c->dbPort, $c->dbName);
        try {
            $pdo = new \PDO($dsn, $c->dbUser, $c->dbPassword, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $pdo->exec("SET TIME ZONE 'UTC'");
            return $pdo;
        } catch (\PDOException $e) {
            throw new ImportException(
                'db_unavailable',
                sprintf('Cannot connect to PostgreSQL at %s:%d (database "%s"): %s', $c->dbHost, $c->dbPort, $c->dbName, $e->getMessage()),
                503,
                $e
            );
        }
    }
}