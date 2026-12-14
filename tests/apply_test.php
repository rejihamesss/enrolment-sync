<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Import\ApplyEngine;
use EnrolmentSync\Import\DiffEngine;
use EnrolmentSync\Schema;

const APPLY_HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

// Same conversion the engine applies, so "equal" means the same instant.
function applyUtc(string $local): string
{
    return (new DateTimeImmutable($local, new DateTimeZone('Pacific/Auckland')))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format(DateTimeInterface::ATOM);
}

function applyPdo(): PDO
{
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);

    return $pdo;
}

function applyRow(array $overrides = []): string
{
    $base = [
        'email' => 'apply1@example.com',
        'first_name' => 'Apply',
        'last_name' => 'One',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11T08:00:00',
    ];

    return implode(',', array_merge($base, $overrides));
}

function applyCsv(string ...$rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'apply-') . '.csv';
    file_put_contents($path, APPLY_HEADER . "\n" . implode("\n", $rows) . "\n");

    return $path;
}

/** Removes everything the test wrote: run bookkeeping cascades to lines/staging. */
function applyCleanup(PDO $pdo, string $csvPath, string ...$emails): void
{
    $pdo->prepare('DELETE FROM import_runs WHERE file_name = ?')->execute([basename($csvPath)]);
    if ($emails !== []) {
        $in = implode(', ', array_fill(0, count($emails), '?'));
        $pdo->prepare("DELETE FROM enrolments WHERE email IN ($in)")->execute($emails);
        $pdo->prepare("DELETE FROM people WHERE email IN ($in)")->execute($emails);
    }
}

test('apply writes creates; re-applying the same file is unchanged and stable', static function (): void {
    $pdo = applyPdo();
    $path = applyCsv(
        applyRow(),
        applyRow(['email' => 'apply2@example.com', 'first_name' => 'Apply', 'last_name' => 'Two'])
    );
    try {
        $engine = new DiffEngine($pdo);
        $apply = new ApplyEngine($pdo, $engine);

        $runId = $engine->startRun($path);
        $counts = $apply->apply($runId, $path);
        assert_eq(2, $counts['create'] ?? -1, 'first apply');

        $stmt = $pdo->prepare(
            'SELECT p.first_name, e.starts_at, e.source_updated_at
             FROM enrolments e JOIN people p ON p.email = e.email WHERE e.email = ?'
        );
        $stmt->execute(['apply1@example.com']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        assert_eq('Apply', $row['first_name']);
        // PDO hands back 'YYYY-MM-DD HH:MM:SS+00'; compare as instants, not strings.
        assert_eq(
            applyUtc('2026-03-11T09:00:00'),
            (new DateTimeImmutable($row['starts_at']))->format(DateTimeInterface::ATOM),
            'stored as UTC'
        );
        assert_eq(
            applyUtc('2026-02-11T08:00:00'),
            (new DateTimeImmutable($row['source_updated_at']))->format(DateTimeInterface::ATOM)
        );

        // Idempotency (blueprint 1): the same file again classifies as unchanged.
        $runId2 = $engine->startRun($path);
        $counts2 = $apply->apply($runId2, $path);
        assert_eq(2, $counts2['unchanged'] ?? -1, 'second apply');

        $stmt = $pdo->prepare('SELECT source_updated_at FROM enrolments WHERE email = ?');
        $stmt->execute(['apply1@example.com']);
        assert_eq(
            applyUtc('2026-02-11T08:00:00'),
            (new DateTimeImmutable((string) $stmt->fetchColumn()))->format(DateTimeInterface::ATOM),
            'stored ts untouched'
        );

        // Staging cleaned up.
        $stmt = $pdo->prepare('SELECT count(*) FROM staging_rows');
        assert_eq(0, (int) $stmt->fetchColumn());
    } finally {
        applyCleanup($pdo, $path, 'apply1@example.com', 'apply2@example.com');
    }
});

test('apply never overwrites newer stored data (stale file loses)', static function (): void {
    $pdo = applyPdo();
    $newer = applyCsv(applyRow(['source_updated_at' => '2026-02-11T08:00:00']));
    $older = applyCsv(applyRow(['last_name' => 'Stale', 'source_updated_at' => '2026-02-01T08:00:00']));
    try {
        $engine = new DiffEngine($pdo);
        $apply = new ApplyEngine($pdo, $engine);

        $run1 = $engine->startRun($newer);
        $apply->apply($run1, $newer);
        $run2 = $engine->startRun($older);
        $counts = $apply->apply($run2, $older);

        assert_eq(1, $counts['skip'] ?? -1, 'older file skipped');
        $stmt = $pdo->prepare('SELECT last_name FROM people WHERE email = ?');
        $stmt->execute(['apply1@example.com']);
        assert_eq('One', $stmt->fetchColumn(), 'stored value kept');
    } finally {
        applyCleanup($pdo, $newer, 'apply1@example.com');
        applyCleanup($pdo, $older);
    }
});

test('dry run (classify) never touches people or enrolments', static function (): void {
    $pdo = applyPdo();
    $path = applyCsv(applyRow());
    try {
        $engine = new DiffEngine($pdo);
        $runId = $engine->startRun($path);
        $counts = $engine->classify($runId, $path);
        assert_eq(1, $counts['create'] ?? -1);

        $stmt = $pdo->query("SELECT count(*) FROM people WHERE email = 'apply1@example.com'");
        assert_eq(0, (int) $stmt->fetchColumn(), 'no people written');
        $stmt = $pdo->query("SELECT count(*) FROM enrolments WHERE email = 'apply1@example.com'");
        assert_eq(0, (int) $stmt->fetchColumn(), 'no enrolments written');
    } finally {
        applyCleanup($pdo, $path);
    }
});

test('CLI import --dry-run --format=json prints exactly the rows JSON', static function (): void {
    $pdo = applyPdo();
    $path = applyCsv(applyRow(), applyRow(['email' => '', 'first_name' => 'Bad']));
    try {
        $cmd = sprintf(
            'php %s import --file %s --dry-run --format=json 2>%s',
            escapeshellarg(__DIR__ . '/../bin/sync'),
            escapeshellarg($path),
            escapeshellarg(tempnam(sys_get_temp_dir(), 'apply-err-'))
        );
        $out = [];
        $code = 1;
        exec($cmd, $out, $code);
        assert_eq(0, $code, 'exit code');
        assert_eq(1, count($out), 'single line of JSON on stdout');

        $data = json_decode($out[0], true);
        assert_eq(true, is_array($data) && isset($data['rows']), 'decodes to {"rows": [...]}');
        assert_eq('create', $data['rows'][0]['action'], 'row 1 create');
        assert_eq('ok', $data['rows'][0]['reason']);
        assert_eq('skip', $data['rows'][1]['action'], 'row 2 skip');
        assert_eq('missing_field', $data['rows'][1]['reason']);
    } finally {
        applyCleanup($pdo, $path);
    }
});
