<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Schema;

// Integration tests: require a live database (run inside the api container).

test('create-schema creates all tables and is idempotent', static function (): void {
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);
    Schema::migrate($pdo); // second run must not fail
    $tables = array_map('strval', $pdo->query(
        "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
    )->fetchAll(PDO::FETCH_COLUMN));
    sort($tables);
    assert_eq(
        ['enrolments', 'import_lines', 'import_runs', 'people', 'staging_rows'],
        $tables
    );
});

test('enrolments enforce unique (email, course_code, role)', static function (): void {
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);
    $email = 'unique-' . bin2hex(random_bytes(6)) . '@example.com';
    $pdo->prepare('INSERT INTO people (email, first_name, last_name) VALUES (?, ?, ?)')
        ->execute([$email, 'T', 'U']);
    $insert = $pdo->prepare(
        'INSERT INTO enrolments (email, course_code, role, starts_at, ends_at, status, source_updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $row = [$email, 'CS101', 'student', '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00',
            'active', '2026-01-01T00:00:00+00:00'];
    $insert->execute($row);
    assert_throws(PDOException::class, static fn () => $insert->execute($row));
    $pdo->prepare('DELETE FROM enrolments WHERE email = ?')->execute([$email]);
    $pdo->prepare('DELETE FROM people WHERE email = ?')->execute([$email]);
});

test('enrolments reject unknown role', static function (): void {
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);
    $email = 'role-' . bin2hex(random_bytes(6)) . '@example.com';
    $pdo->prepare('INSERT INTO people (email, first_name, last_name) VALUES (?, ?, ?)')
        ->execute([$email, 'T', 'U']);
    assert_throws(PDOException::class, static fn () => $pdo->prepare(
        'INSERT INTO enrolments (email, course_code, role, starts_at, ends_at, status, source_updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$email, 'CS101', 'principal', '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00',
                'active', '2026-01-01T00:00:00+00:00']));
    $pdo->prepare('DELETE FROM people WHERE email = ?')->execute([$email]);
});
