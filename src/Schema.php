<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;
use Throwable;

/**
 * Database schema. All statements are idempotent (IF NOT EXISTS), so
 * create-schema can be run any number of times.
 */
final class Schema
{
    public const STATEMENTS = [
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS people (
            email       text PRIMARY KEY,
            first_name  text NOT NULL,
            last_name   text NOT NULL,
            updated_at  timestamptz NOT NULL DEFAULT now()
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS enrolments (
            email             text NOT NULL REFERENCES people(email),
            course_code       text NOT NULL,
            role              text NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
            starts_at         timestamptz NOT NULL,
            ends_at           timestamptz NOT NULL,
            status            text NOT NULL CHECK (status IN ('active', 'suspended')),
            source_updated_at timestamptz NOT NULL,
            PRIMARY KEY (email, course_code, role),
            CHECK (ends_at >= starts_at)
        )
        SQL,
        <<<'SQL'
        CREATE INDEX IF NOT EXISTS enrolments_source_updated_at_idx
            ON enrolments (source_updated_at)
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS import_runs (
            id          uuid PRIMARY KEY,
            file_name   text NOT NULL,
            file_hash   text NOT NULL,
            created_at  timestamptz NOT NULL DEFAULT now(),
            counts      jsonb NOT NULL DEFAULT '{}'::jsonb
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS import_lines (
            run_id      uuid NOT NULL REFERENCES import_runs(id) ON DELETE CASCADE,
            line        integer NOT NULL,
            email       text,
            course_code text,
            role        text,
            action      text NOT NULL CHECK (action IN ('create', 'update', 'unchanged', 'skip', 'conflict')),
            reason      text NOT NULL,
            payload     jsonb,
            PRIMARY KEY (run_id, line)
        )
        SQL,
        <<<'SQL'
        CREATE INDEX IF NOT EXISTS import_lines_action_idx
            ON import_lines (run_id, action)
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS staging_rows (
            run_id            uuid NOT NULL REFERENCES import_runs(id) ON DELETE CASCADE,
            line              integer NOT NULL,
            email             text NOT NULL,
            first_name        text NOT NULL,
            last_name         text NOT NULL,
            course_code       text NOT NULL,
            role              text NOT NULL,
            starts_at         timestamptz NOT NULL,
            ends_at           timestamptz NOT NULL,
            status            text NOT NULL,
            source_updated_at timestamptz NOT NULL,
            raw               jsonb NOT NULL,
            PRIMARY KEY (run_id, line)
        )
        SQL,
    ];

    public static function migrate(PDO $pdo): int
    {
        $pdo->beginTransaction();
        try {
            foreach (self::STATEMENTS as $sql) {
                $pdo->exec($sql);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return count(self::STATEMENTS);
    }
}
