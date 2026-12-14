<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Import\DiffEngine;
use EnrolmentSync\Schema;

const DIFF_HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';

// Stored rows live in UTC; file timestamps are Auckland local. Seed with the
// same conversion the engine applies so "equal" means the same instant.
function aucklandUtc(string $local): string
{
    return (new DateTimeImmutable($local, new DateTimeZone('Pacific/Auckland')))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format(DateTimeInterface::ATOM);
}

function diffPdo(): PDO
{
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);

    return $pdo;
}

function diffRow(array $overrides = []): string
{
    $base = [
        'email' => 'a@example.com',
        'first_name' => 'A',
        'last_name' => 'B',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11T08:00:00',
        'notes' => '',
    ];

    return implode(',', array_merge($base, $overrides));
}

function diffCsv(string ...$rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'diff-') . '.csv';
    file_put_contents($path, DIFF_HEADER . "\n" . implode("\n", $rows) . "\n");

    return $path;
}

/** @return array<int, array<string, mixed>> keyed by line */
function diffIndexed(PDO $pdo, string $runId): array
{
    $stmt = $pdo->prepare(
        'SELECT line, action, reason, email, course_code, role
         FROM import_lines WHERE run_id = ? ORDER BY line'
    );
    $stmt->execute([$runId]);

    return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'line');
}

function diffCleanup(PDO $pdo, string ...$emails): void
{
    if ($emails === []) {
        return;
    }
    $in = implode(', ', array_fill(0, count($emails), '?'));
    $pdo->prepare("DELETE FROM enrolments WHERE email IN ($in)")->execute($emails);
    $pdo->prepare("DELETE FROM people WHERE email IN ($in)")->execute($emails);
}

test('sample file classifies deterministically against a clean DB', static function (): void {
    $pdo = diffPdo();
    // Dev DB only: make the sample's expected counts independent of prior state.
    $pdo->exec("DELETE FROM enrolments WHERE email LIKE '%@example.com'");
    $pdo->exec("DELETE FROM people WHERE email LIKE '%@example.com'");

    $engine = new DiffEngine($pdo);
    $sample = __DIR__ . '/../sample/enrolments_sample.csv';
    $runId = $engine->startRun($sample);
    $counts = $engine->classify($runId, $sample);

    assert_eq(32, $counts['create'] ?? -1);
    assert_eq(2, $counts['skip'] ?? -1);
    assert_eq(2, $counts['conflict'] ?? -1);

    $byLine = diffIndexed($pdo, $runId);
    assert_eq(36, count($byLine));
    assert_eq('invalid_email', $byLine[5]['reason']);
    assert_eq('missing_field', $byLine[10]['reason']);
    // The case-variant pair (user15 / USER15) shares email+course with different roles.
    assert_eq('conflict', $byLine[15]['action']);
    assert_eq('role_conflict_in_file', $byLine[15]['reason']);
    assert_eq('conflict', $byLine[16]['action']);
    assert_eq('role_conflict_in_file', $byLine[16]['reason']);

    // Staging is cleaned up after classification.
    $stmt = $pdo->prepare('SELECT count(*) FROM staging_rows WHERE run_id = ?');
    $stmt->execute([$runId]);
    assert_eq(0, (int) $stmt->fetchColumn());

    $pdo->prepare('DELETE FROM import_runs WHERE id = ?')->execute([$runId]);
});

test('first occurrence wins; later duplicates are stale_source or duplicate_in_file', static function (): void {
    $pdo = diffPdo();
    $engine = new DiffEngine($pdo);
    $path = diffCsv(
        diffRow(['email' => 'dup@example.com', 'source_updated_at' => '2026-02-10T08:00:00']),
        diffRow(['email' => 'dup@example.com', 'source_updated_at' => '2026-02-01T08:00:00']),
        diffRow(['email' => 'dup@example.com', 'source_updated_at' => '2026-02-11T08:00:00'])
    );
    $runId = $engine->startRun($path);
    $counts = $engine->classify($runId, $path);

    $byLine = diffIndexed($pdo, $runId);
    assert_eq('create', $byLine[1]['action']);
    assert_eq('ok', $byLine[1]['reason']);
    assert_eq('skip', $byLine[2]['action']);
    assert_eq('stale_source', $byLine[2]['reason']);
    assert_eq('skip', $byLine[3]['action']);
    assert_eq('duplicate_in_file', $byLine[3]['reason']);
    assert_eq(1, $counts['create'] ?? -1);
    assert_eq(2, $counts['skip'] ?? -1);

    unlink($path);
    $pdo->prepare('DELETE FROM import_runs WHERE id = ?')->execute([$runId]);
});

test('role conflict marks every row of the email+course group, other courses unaffected', static function (): void {
    $pdo = diffPdo();
    $engine = new DiffEngine($pdo);
    $path = diffCsv(
        diffRow(['email' => 'conflict@example.com', 'role' => 'student']),
        diffRow(['email' => 'conflict@example.com', 'role' => 'teacher']),
        diffRow(['email' => 'conflict@example.com', 'course_code' => 'CS102'])
    );
    $runId = $engine->startRun($path);
    $engine->classify($runId, $path);

    $byLine = diffIndexed($pdo, $runId);
    assert_eq('conflict', $byLine[1]['action']);
    assert_eq('role_conflict_in_file', $byLine[1]['reason']);
    assert_eq('conflict', $byLine[2]['action']);
    assert_eq('role_conflict_in_file', $byLine[2]['reason']);
    assert_eq('create', $byLine[3]['action']);
    assert_eq('ok', $byLine[3]['reason']);

    unlink($path);
    $pdo->prepare('DELETE FROM import_runs WHERE id = ?')->execute([$runId]);
});

test('database comparison: stale, equal and newer source_updated_at', static function (): void {
    $pdo = diffPdo();
    $engine = new DiffEngine($pdo);
    $email = 'dbdiff@example.com';

    // Stored row mirrors diffRow()'s defaults (first_name 'A') so the
    // "identical fields" case below really is identical.
    $pdo->prepare('INSERT INTO people (email, first_name, last_name) VALUES (?, ?, ?)')
        ->execute([$email, 'A', 'Stored']);
    $pdo
        ->prepare('INSERT INTO enrolments (email, course_code, role, starts_at, ends_at, status, source_updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([
            $email, 'CS101', 'student',
            aucklandUtc('2026-03-11T09:00:00'), aucklandUtc('2026-11-11T17:00:00'),
            'active', aucklandUtc('2026-02-01T08:00:00'),
        ]);

    $classifyOne = static function (array $overrides) use ($engine, $pdo, $email): array {
        $path = diffCsv(diffRow(array_merge(['email' => $email, 'last_name' => 'Stored'], $overrides)));
        $runId = $engine->startRun($path);
        $engine->classify($runId, $path);
        $lines = diffIndexed($pdo, $runId);
        $pdo->prepare('DELETE FROM import_runs WHERE id = ?')->execute([$runId]);
        unlink($path);

        return $lines[1];
    };

    $older = $classifyOne(['source_updated_at' => '2026-01-01T08:00:00']);
    assert_eq('skip', $older['action']);
    assert_eq('stale_source', $older['reason']);

    $equalSame = $classifyOne(['source_updated_at' => '2026-02-01T08:00:00']);
    assert_eq('unchanged', $equalSame['action']);
    assert_eq('ok', $equalSame['reason']);

    // Equal timestamp wins over differing fields: still unchanged.
    $equalChanged = $classifyOne(['source_updated_at' => '2026-02-01T08:00:00', 'first_name' => 'New']);
    assert_eq('unchanged', $equalChanged['action']);

    $newerChanged = $classifyOne(['source_updated_at' => '2026-03-01T08:00:00', 'first_name' => 'New']);
    assert_eq('update', $newerChanged['action']);
    assert_eq('ok', $newerChanged['reason']);

    // Newer timestamp but identical fields: nothing to do.
    $newerSame = $classifyOne(['source_updated_at' => '2026-03-01T08:00:00']);
    assert_eq('unchanged', $newerSame['action']);

    diffCleanup($pdo, $email);
});
