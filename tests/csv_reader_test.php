<?php

declare(strict_types=1);

use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\ParsedRow;

const READER_HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';

function readerRow(array $overrides = []): string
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

    return implode(',', array_map(
        static fn ($value): string => (string) $value,
        array_merge($base, $overrides),
    ));
}

function readerParse(string $csvBody): array
{
    $path = tempnam(sys_get_temp_dir(), 'sync-csv-');
    file_put_contents($path, READER_HEADER . "\n" . $csvBody);
    try {
        return iterator_to_array((new CsvReader())->read($path), false);
    } finally {
        unlink($path);
    }
}

test('valid row is accepted with normalised email and names', static function (): void {
    $rows = readerParse("  Mei@Example.COM ,John   Paul ,O'Brien,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,whatever\n");
    assert_eq(1, count($rows));
    $row = $rows[0];
    assert_eq(true, $row->isValid());
    assert_eq(1, $row->line);
    assert_eq('mei@example.com', $row->email);
    assert_eq('John Paul', $row->firstName);   // whitespace collapsed, casing kept
    assert_eq("O'Brien", $row->lastName);
    assert_eq('CS101', $row->courseCode);
});

test('Auckland local timestamps convert to UTC on both sides of DST', static function (): void {
    // 2026-03-11 is NZDT (UTC+13), 2026-07-15 is NZST (UTC+12)
    $rows = readerParse(readerRow(['starts_at' => '2026-03-11T09:00:00']) . "\n"
        . readerRow(['email' => 'b@example.com', 'starts_at' => '2026-07-15T09:00:00']) . "\n");
    assert_eq('2026-03-10T20:00:00+00:00', $rows[0]->startsAtUtc->format(DateTimeInterface::ATOM));
    assert_eq('2026-07-14T21:00:00+00:00', $rows[1]->startsAtUtc->format(DateTimeInterface::ATOM));
});

test('empty required field is missing_field', static function (): void {
    $rows = readerParse(readerRow(['last_name' => '']) . "\n");
    assert_eq(false, $rows[0]->isValid());
    assert_eq('missing_field', $rows[0]->reason);
});

test('malformed email is invalid_email', static function (): void {
    $rows = readerParse(readerRow(['email' => 'john@example.com@example.com']) . "\n");
    assert_eq('invalid_email', $rows[0]->reason);
});

test('nonexistent date is bad_date', static function (): void {
    $rows = readerParse(readerRow(['starts_at' => '2026-02-30T09:00:00']) . "\n");
    assert_eq('bad_date', $rows[0]->reason);
});

test('garbage date is bad_date', static function (): void {
    $rows = readerParse(readerRow(['ends_at' => 'not-a-date']) . "\n");
    assert_eq('bad_date', $rows[0]->reason);
});

test('ends before starts is ends_before_start', static function (): void {
    $rows = readerParse(readerRow(['starts_at' => '2026-03-11T09:00:00', 'ends_at' => '2026-03-10T09:00:00']) . "\n");
    assert_eq('ends_before_start', $rows[0]->reason);
});

test('validation runs in spec order: missing_field beats invalid_email', static function (): void {
    $rows = readerParse(readerRow(['email' => 'nope', 'last_name' => '']) . "\n");
    assert_eq('missing_field', $rows[0]->reason);
});

test('validation runs in spec order: invalid_email beats bad_date', static function (): void {
    $rows = readerParse(readerRow(['email' => 'nope', 'starts_at' => '2026-02-30T09:00:00']) . "\n");
    assert_eq('invalid_email', $rows[0]->reason);
});

test('invalid role value is rejected', static function (): void {
    $rows = readerParse(readerRow(['role' => 'principal']) . "\n");
    assert_eq(false, $rows[0]->isValid());
});

test('blank lines are skipped but keep line numbers', static function (): void {
    $rows = readerParse(readerRow() . "\n\n" . readerRow(['email' => 'c@example.com']) . "\n");
    assert_eq(2, count($rows));
    assert_eq(1, $rows[0]->line);
    assert_eq(3, $rows[1]->line);
});

test('short rows are missing_field, not a crash', static function (): void {
    $rows = readerParse("x@y.com,Only,Two\n");
    assert_eq(1, count($rows));
    assert_eq('missing_field', $rows[0]->reason);
    assert_eq(1, $rows[0]->line);
});

test('header without required columns is a clear error', static function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sync-csv-');
    file_put_contents($path, "email,foo\na@b.c,x\n");
    try {
        assert_throws(RuntimeException::class, static function () use ($path): void {
            iterator_to_array((new CsvReader())->read($path));
        });
    } finally {
        unlink($path);
    }
});

test('header casing from other exporters is tolerated', static function (): void {
    // Files come from several exporting systems, so header casing is not reliable.
    $header = ' Email ,FIRST_NAME,Last_Name,COURSE_CODE,Role,Starts_At,Ends_At,Status,Source_Updated_At,Notes';
    $row = readerRow();
    $path = tempnam(sys_get_temp_dir(), 'sync-csv-');
    file_put_contents($path, $header . "\n" . $row . "\n");
    try {
        $rows = iterator_to_array((new CsvReader())->read($path), false);
        assert_eq(1, count($rows));
        assert_eq('a@example.com', $rows[0]->email);
    } finally {
        unlink($path);
    }
});

test('missing file is a clear error', static function (): void {
    assert_throws(RuntimeException::class, static fn () => iterator_to_array((new CsvReader())->read('/no/such/file.csv')));
});

test('sample file parses with exactly two rejects', static function (): void {
    $sample = __DIR__ . '/../sample/enrolments_sample.csv';
    assert_eq(true, is_file($sample));
    $rows = iterator_to_array((new CsvReader())->read($sample), false);
    assert_eq(36, count($rows));
    $rejects = array_values(array_filter($rows, static fn (ParsedRow $r): bool => !$r->isValid()));
    assert_eq(2, count($rejects));
    assert_eq(5, $rejects[0]->line);
    assert_eq('invalid_email', $rejects[0]->reason);
    assert_eq(10, $rejects[1]->line);
    assert_eq('missing_field', $rejects[1]->reason);
    // The case-variant pair normalises to the same email (role conflict is the diff engine's job, step 4).
    $lines = [];
    foreach ($rows as $row) {
        $lines[$row->line] = $row->email;
    }
    assert_eq('user15@example.com', $lines[16]);
});
