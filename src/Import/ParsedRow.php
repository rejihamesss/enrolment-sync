<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

/**
 * One CSV data row after parsing/validation.
 * reason === null means the row is valid; otherwise it was rejected and the
 * reason is one of: missing_field, invalid_email, bad_date, ends_before_start.
 * raw keeps the original cell values (keyed by column name) for rejects.csv.
 */
final class ParsedRow
{
    /** @param array<string, string> $raw */
    private function __construct(
        public readonly int $line,
        public readonly ?string $reason,
        public readonly ?string $email,
        public readonly ?string $firstName,
        public readonly ?string $lastName,
        public readonly ?string $courseCode,
        public readonly ?string $role,
        public readonly ?DateTimeImmutable $startsAtUtc,
        public readonly ?DateTimeImmutable $endsAtUtc,
        public readonly ?string $status,
        public readonly ?DateTimeImmutable $sourceUpdatedAtUtc,
        public readonly array $raw,
    ) {
    }

    /** @param array<string, string> $raw */
    public static function reject(int $line, string $reason, array $raw): self
    {
        return new self($line, $reason, null, null, null, null, null, null, null, null, null, $raw);
    }

    /** @param array<string, string> $raw */
    public static function accept(
        int $line,
        string $email,
        string $firstName,
        string $lastName,
        string $courseCode,
        string $role,
        DateTimeImmutable $startsAtUtc,
        DateTimeImmutable $endsAtUtc,
        string $status,
        DateTimeImmutable $sourceUpdatedAtUtc,
        array $raw,
    ): self {
        return new self(
            $line,
            null,
            $email,
            $firstName,
            $lastName,
            $courseCode,
            $role,
            $startsAtUtc,
            $endsAtUtc,
            $status,
            $sourceUpdatedAtUtc,
            $raw,
        );
    }

    public function isValid(): bool
    {
        return $this->reason === null;
    }
}
