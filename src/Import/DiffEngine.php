<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeInterface;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Classifies one import run: streams valid rows into staging_rows, then runs
 * all in-file and against-database checks in SQL, writing verdicts into
 * import_lines. A dry run must not modify the database: application tables
 * (people, enrolments) are never touched here; staging and run bookkeeping
 * are, because re-running the diff under lock at apply time is the design.
 */
final class DiffEngine
{
    private const STAGE_CHUNK = 500;

    // In-file rules win over database rules:
    //  1. role_conflict_in_file: same email+course, different roles -> every row of the group conflicts
    //  2. same email+course+role: first row by line wins; later rows skip,
    //     stale_source when older than the winner's source_updated_at, else duplicate_in_file
    //  3. winners vs enrolments: no row -> create; older ts -> skip/stale_source;
    //     equal ts -> unchanged; newer ts with different tracked fields -> update; else unchanged
    private const CLASSIFY_SQL = <<<'SQL'
        WITH staged AS (
            SELECT * FROM staging_rows WHERE run_id = :run
        ),
        conflicts AS (
            SELECT email, course_code
            FROM staged
            GROUP BY email, course_code
            HAVING count(DISTINCT role) > 1
        ),
        ranked AS (
            SELECT s.*,
                row_number() OVER w AS rn,
                first_value(s.source_updated_at) OVER (
                    PARTITION BY s.email, s.course_code, s.role
                    ORDER BY s.line
                    ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING
                ) AS first_ts
            FROM staged s
            WINDOW w AS (PARTITION BY s.email, s.course_code, s.role ORDER BY s.line)
        )
        INSERT INTO import_lines (run_id, line, email, course_code, role, action, reason, payload)
        SELECT
            r.run_id,
            r.line,
            r.email,
            r.course_code,
            r.role,
            CASE
                WHEN c.email IS NOT NULL THEN 'conflict'
                WHEN r.rn > 1 THEN 'skip'
                WHEN e.email IS NULL THEN 'create'
                WHEN r.source_updated_at < e.source_updated_at THEN 'skip'
                WHEN r.source_updated_at = e.source_updated_at THEN 'unchanged'
                WHEN (r.first_name, r.last_name, r.starts_at, r.ends_at, r.status)
                     IS DISTINCT FROM
                     (p.first_name, p.last_name, e.starts_at, e.ends_at, e.status) THEN 'update'
                ELSE 'unchanged'
            END,
            CASE
                WHEN c.email IS NOT NULL THEN 'role_conflict_in_file'
                WHEN r.rn > 1 AND r.source_updated_at < r.first_ts THEN 'stale_source'
                WHEN r.rn > 1 THEN 'duplicate_in_file'
                WHEN e.email IS NULL THEN 'ok'
                WHEN r.source_updated_at < e.source_updated_at THEN 'stale_source'
                ELSE 'ok'
            END,
            jsonb_build_object(
                'first_name', r.first_name,
                'last_name', r.last_name,
                'starts_at', r.starts_at,
                'ends_at', r.ends_at,
                'status', r.status,
                'source_updated_at', r.source_updated_at
            )
        FROM ranked r
        LEFT JOIN conflicts c
            ON c.email = r.email AND c.course_code = r.course_code
        LEFT JOIN enrolments e
            ON e.email = r.email AND e.course_code = r.course_code AND e.role = r.role
        LEFT JOIN people p
            ON p.email = e.email
        SQL;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Records a new import run and returns its id. $displayName is the user-visible file name (uploads). */
    public function startRun(string $path, ?string $displayName = null): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Cannot read CSV file: {$path}");
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException("Cannot hash file: {$path}");
        }
        $runId = self::uuid4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO import_runs (id, file_name, file_hash) VALUES (?, ?, ?)'
        );
        $stmt->execute([$runId, basename($displayName ?? $path) ?: basename($path), $hash]);

        return $runId;
    }

    /**
     * Classifies the run in its own transaction (dry-run path): run record,
     * staging and import_lines are written; people/enrolments never are.
     *
     * @return array<string, int> per-action counts, e.g. ['create' => 32, 'skip' => 2]
     */
    public function classify(string $runId, string $path): array
    {
        $this->pdo->beginTransaction();
        try {
            $counts = $this->stageAndClassify($runId, $path);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        // Staging is scratch; cleaned after commit so ApplyEngine can keep it for upserts.
        $this->pdo->prepare('DELETE FROM staging_rows WHERE run_id = ?')->execute([$runId]);

        return $counts;
    }

    /**
     * Streams $path into staging and classifies the run. Caller manages the
     * transaction: classify() wraps it, ApplyEngine re-runs it under the
     * advisory lock so the applied plan can never be stale.
     *
     * @return array<string, int>
     */
    public function stageAndClassify(string $runId, string $path): array
    {
        $stageBatch = [];
        $rejectBatch = [];

        foreach ((new CsvReader())->read($path) as $row) {
            if ($row->isValid()) {
                $stageBatch[] = [
                    $runId,
                    $row->line,
                    (string) $row->email,
                    (string) $row->firstName,
                    (string) $row->lastName,
                    (string) $row->courseCode,
                    (string) $row->role,
                    $this->utc($row->startsAtUtc),
                    $this->utc($row->endsAtUtc),
                    (string) $row->status,
                    $this->utc($row->sourceUpdatedAtUtc),
                    json_encode($row->raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ];
                if (count($stageBatch) >= self::STAGE_CHUNK) {
                    $this->insertStaged($stageBatch);
                    $stageBatch = [];
                }
            } else {
                $rejectBatch[] = [
                    $runId,
                    $row->line,
                    $row->raw['email'] !== '' ? $row->raw['email'] : null,
                    $row->raw['course_code'] !== '' ? $row->raw['course_code'] : null,
                    $row->raw['role'] !== '' ? $row->raw['role'] : null,
                    'skip',
                    (string) $row->reason,
                    json_encode($row->raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ];
                if (count($rejectBatch) >= self::STAGE_CHUNK) {
                    $this->insertRejected($rejectBatch);
                    $rejectBatch = [];
                }
            }
        }
        $this->insertStaged($stageBatch);
        $this->insertRejected($rejectBatch);

        $this->pdo->prepare(self::CLASSIFY_SQL)->execute(['run' => $runId]);
        $counts = $this->recordCounts($runId);

        return $counts;
    }

    /**
     * @param list<array<int, mixed>> $rows
     */
    private function insertStaged(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $placeholders = [];
        foreach ($rows as $ignored) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)';
        }
        $sql = 'INSERT INTO staging_rows (run_id, line, email, first_name, last_name,'
            . ' course_code, role, starts_at, ends_at, status, source_updated_at, raw) VALUES '
            . implode(', ', $placeholders);
        $this->pdo->prepare($sql)->execute($this->flatten($rows));
    }

    /**
     * @param list<array<int, mixed>> $rows
     */
    private function insertRejected(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $placeholders = [];
        foreach ($rows as $ignored) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?::jsonb)';
        }
        $sql = 'INSERT INTO import_lines (run_id, line, email, course_code, role,'
            . ' action, reason, payload) VALUES '
            . implode(', ', $placeholders);
        $this->pdo->prepare($sql)->execute($this->flatten($rows));
    }

    /**
     * @param list<list<mixed>> $rows
     * @return list<mixed>
     */
    private function flatten(array $rows): array
    {
        $flat = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $flat[] = $value;
            }
        }

        return $flat;
    }

    /**
     * @return array<string, int>
     */
    private function recordCounts(string $runId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT action, count(*) AS n FROM import_lines WHERE run_id = ? GROUP BY action'
        );
        $stmt->execute([$runId]);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(string) $row['action']] = (int) $row['n'];
        }
        ksort($counts);
        $this->pdo
            ->prepare('UPDATE import_runs SET counts = ?::jsonb WHERE id = ?')
            ->execute([json_encode($counts, JSON_UNESCAPED_SLASHES), $runId]);

        return $counts;
    }

    private function utc(?DateTimeInterface $when): string
    {
        if ($when === null) {
            throw new RuntimeException('Internal error: valid row missing timestamp');
        }

        return $when->format(DateTimeInterface::ATOM);
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
