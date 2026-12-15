<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Generator;
use RuntimeException;

/**
 * Streams a CSV file and validates each row. Memory-safe by design: rows are
 * yielded one at a time, the file is never held in memory.
 *
 * Timestamps in the file are ISO-8601 local time of the institution
 * (Pacific/Auckland, no offset); they are converted to UTC here.
 */
final class CsvReader
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    private const ROLES = ['student', 'teacher', 'assistant'];
    private const STATUSES = ['active', 'suspended'];
    private const LOCAL_TZ = 'Pacific/Auckland';

    /** @return Generator<int, ParsedRow> */
    public function read(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Cannot read CSV file: {$path}");
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Cannot open CSV file: {$path}");
        }

        try {
            // escape='' : PHP 8.4 deprecates the default backslash escaping.
            $header = fgetcsv($handle, 0, ',', '"', '');
            if ($header === false) {
                throw new RuntimeException("CSV file is empty: {$path}");
            }

            $map = [];
            foreach ($header as $index => $name) {
                // Strip a UTF-8 BOM if the exporter added one. Files come from
                // several exporting systems, so header casing is not reliable:
                // match case-insensitively.
                $map[mb_strtolower(str_replace("\xEF\xBB\xBF", '', trim((string) $name)))] = $index;
            }
            $missing = array_values(array_diff(self::REQUIRED_COLUMNS, array_keys($map)));
            if ($missing !== []) {
                throw new RuntimeException(
                    'CSV is missing required column(s): ' . implode(', ', $missing)
                );
            }

            // line is the 1-based data row, header excluded (per spec).
            $line = 0;
            while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $line++;

                /** @var array<string, string> $raw */
                $raw = [];
                foreach ($map as $name => $index) {
                    $raw[$name] = isset($cells[$index]) ? trim((string) $cells[$index]) : '';
                }

                // Blank lines consume a line number but are not records.
                // Extra columns beyond the required ones (e.g. notes) are ignored.
                if (implode('', array_values($raw)) === '') {
                    continue;
                }

                yield $this->validate($line, $raw);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param array<string, string> $raw */
    private function validate(int $line, array $raw): ParsedRow
    {
        foreach (self::REQUIRED_COLUMNS as $column) {
            if ($raw[$column] === '') {
                return ParsedRow::reject($line, 'missing_field', $raw);
            }
        }

        $email = mb_strtolower($raw['email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ParsedRow::reject($line, 'invalid_email', $raw);
        }

        // No dedicated reason code exists for invalid role/status values; they
        // are reported as missing_field. The raw payload keeps the actual value
        // so rejects.csv can show what was wrong.
        if (!in_array($raw['role'], self::ROLES, true)) {
            return ParsedRow::reject($line, 'missing_field', $raw);
        }
        if (!in_array($raw['status'], self::STATUSES, true)) {
            return ParsedRow::reject($line, 'missing_field', $raw);
        }

        $startsAt = self::parseTimestamp($raw['starts_at']);
        if ($startsAt === null) {
            return ParsedRow::reject($line, 'bad_date', $raw);
        }
        $endsAt = self::parseTimestamp($raw['ends_at']);
        if ($endsAt === null) {
            return ParsedRow::reject($line, 'bad_date', $raw);
        }
        $sourceUpdatedAt = self::parseTimestamp($raw['source_updated_at']);
        if ($sourceUpdatedAt === null) {
            return ParsedRow::reject($line, 'bad_date', $raw);
        }
        if ($endsAt < $startsAt) {
            return ParsedRow::reject($line, 'ends_before_start', $raw);
        }

        return ParsedRow::accept(
            $line,
            $email,
            self::normalizeName($raw['first_name']),
            self::normalizeName($raw['last_name']),
            $raw['course_code'],
            $raw['role'],
            $startsAt,
            $endsAt,
            $raw['status'],
            $sourceUpdatedAt,
            $raw,
        );
    }

    /**
     * Strict ISO-8601 local timestamp (date, optionally T/space + time,
     * optional seconds/fraction) interpreted in the institution timezone,
     * returned in UTC. Null when unparseable or not a real date/time.
     */
    private static function parseTimestamp(string $value): ?DateTimeImmutable
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $value, $m)) {
            return null;
        }
        // The DateTime constructor silently rolls impossible dates over
        // (2026-02-30 -> 03-02), so the calendar is checked explicitly.
        // Fractional seconds, if present, are truncated.
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $hour = isset($m[4]) ? (int) $m[4] : 0;
        $minute = isset($m[5]) ? (int) $m[5] : 0;
        $second = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        $normalized = sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d',
            (int) $m[1], (int) $m[2], (int) $m[3], $hour, $minute, $second
        );
        try {
            $local = new DateTimeImmutable($normalized, new DateTimeZone(self::LOCAL_TZ));
        } catch (Exception) {
            return null;
        }

        return $local->setTimezone(new DateTimeZone('UTC'));
    }

    // Trim + collapse internal whitespace runs. Casing is never changed.
    private static function normalizeName(string $value): string
    {
        return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    }
}
