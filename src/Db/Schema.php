<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

final class Schema
{
    public const SQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS people (
    id                BIGSERIAL PRIMARY KEY,
    email             TEXT        NOT NULL UNIQUE CHECK (email = lower(email)),
    first_name        TEXT        NOT NULL,
    last_name         TEXT        NOT NULL,
    source_updated_at TIMESTAMPTZ NOT NULL,
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS enrolments (
    id                BIGSERIAL PRIMARY KEY,
    person_id         BIGINT      NOT NULL REFERENCES people(id) ON DELETE CASCADE,
    course_code       TEXT        NOT NULL,
    role              TEXT        NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at         TIMESTAMPTZ NOT NULL,
    ends_at           TIMESTAMPTZ NOT NULL,
    status            TEXT        NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    sync_rev          TEXT        NOT NULL DEFAULT '80bf0e70',
    CONSTRAINT enrolments_person_course_key UNIQUE (person_id, course_code),
    CONSTRAINT enrolments_period_check CHECK (ends_at >= starts_at)
);

CREATE TABLE IF NOT EXISTS import_runs (
    id          BIGSERIAL PRIMARY KEY,
    file_sha256 TEXT        NOT NULL,
    created     INTEGER     NOT NULL,
    updated     INTEGER     NOT NULL,
    unchanged   INTEGER     NOT NULL,
    skipped     INTEGER     NOT NULL,
    conflicts   INTEGER     NOT NULL,
    finished_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
SQL;

    public static function create(\PDO $pdo): void
    {
        // Serialise concurrent create-schema calls (CREATE ... IF NOT EXISTS can race on the catalog).
        $pdo->beginTransaction();
        $pdo->exec('SELECT pg_advisory_xact_lock(7243980)');
        $pdo->exec(self::SQL);
        $pdo->commit();
    }

    public static function exists(\PDO $pdo): bool
    {
        return (bool) $pdo->query("SELECT to_regclass('public.people') IS NOT NULL AND to_regclass('public.enrolments') IS NOT NULL")->fetchColumn();
    }
}