<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use PDO;
use Throwable;

/**
 * Applies a classified run: one transaction holding a single advisory lock
 * that serialises all imports. The diff is re-run under the lock (same code
 * path as preview), so a concurrent import can never make the plan stale.
 */
final class ApplyEngine
{
    public function __construct(private readonly PDO $pdo, private readonly DiffEngine $diff)
    {
    }

    /**
     * @return array<string, int> per-action counts of the run as applied
     */
    public function apply(string $runId, string $path): array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment_sync'))");
            // Re-run the diff from scratch: the file may have changed since preview.
            $this->pdo->prepare('DELETE FROM staging_rows WHERE run_id = ?')->execute([$runId]);
            $this->pdo->prepare('DELETE FROM import_lines WHERE run_id = ?')->execute([$runId]);
            $counts = $this->diff->stageAndClassify($runId, $path);
            $this->upsert($runId);
            $this->pdo->prepare('DELETE FROM staging_rows WHERE run_id = ?')->execute([$runId]);
            $this->pdo->commit();

            return $counts;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Upserts only the rows the diff classified as create/update. */
    private function upsert(string $runId): void
    {
        $applied = "FROM staging_rows s
            JOIN import_lines l ON l.run_id = s.run_id AND l.line = s.line
            WHERE s.run_id = :run AND l.action IN ('create', 'update')";

        $this->pdo->prepare(
            "INSERT INTO people (email, first_name, last_name, updated_at)
            SELECT s.email, s.first_name, s.last_name, now() {$applied}
            ON CONFLICT (email) DO UPDATE
            SET first_name = EXCLUDED.first_name, last_name = EXCLUDED.last_name, updated_at = now()"
        )->execute(['run' => $runId]);

        $this->pdo->prepare(
            "INSERT INTO enrolments (email, course_code, role, starts_at, ends_at, status, source_updated_at)
            SELECT s.email, s.course_code, s.role, s.starts_at, s.ends_at, s.status, s.source_updated_at {$applied}
            ON CONFLICT (email, course_code, role) DO UPDATE
            SET starts_at = EXCLUDED.starts_at, ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status, source_updated_at = EXCLUDED.source_updated_at"
        )->execute(['run' => $runId]);
    }
}
