<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Schema;

const CONC_N = 25;

/** Writes CONC_N rows all sharing conc1..CONC_N@example.com, tagged $who, stamped $updated. */
function concCsv(string $path, string $who, string $updated): string
{
    $fh = fopen($path, 'wb');
    fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
    for ($i = 1; $i <= CONC_N; $i++) {
        fwrite($fh, sprintf(
            "conc%d@example.com,%s,Sync,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,%s\n",
            $i, $who, $updated
        ));
    }
    fclose($fh);

    return $path;
}

test('two applies in parallel: no deadlock, newer source_updated_at wins', static function (): void {
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);
    $pdo->prepare("DELETE FROM enrolments WHERE email LIKE 'conc%@example.com'")->execute();
    $pdo->prepare("DELETE FROM people WHERE email LIKE 'conc%@example.com'")->execute();
    $pdo->prepare("DELETE FROM import_runs WHERE file_name LIKE 'conc-%'")->execute();

    // Both files carry the SAME emails; only source_updated_at (and the name tag) differ,
    // so the correct final state is deterministic regardless of which apply wins the lock.
    $specs = [['old', '2026-02-01T08:00:00'], ['new', '2026-03-01T08:00:00']];
    $procs = [];
    $paths = [];
    $logs = [];
    try {
        foreach ($specs as [$tag, $updated]) {
            $path = concCsv(tempnam(sys_get_temp_dir(), 'conc-') . '.csv', ucfirst($tag), $updated);
            $paths[] = $path;
            $log = tempnam(sys_get_temp_dir(), "conclog-{$tag}-");
            $logs[$tag] = $log;
            // Redirect to a log file instead of pipes: on failure we need the child's
            // stderr in the assert message, and unread pipes hide it.
            $proc = proc_open(
                sprintf(
                    'php %s import --file=%s > %s 2>&1',
                    escapeshellarg(__DIR__ . '/../bin/sync'),
                    escapeshellarg($path),
                    escapeshellarg($log)
                ),
                [],
                $pipes
            );
            if (!is_resource($proc)) {
                throw new RuntimeException("could not start apply process for {$tag}");
            }
            $procs[$tag] = $proc;
        }

        $exits = [];
        foreach ($procs as $tag => $proc) {
            $exits[$tag] = proc_close($proc);
        }
        if ($exits !== ['old' => 0, 'new' => 0]) {
            $detail = [];
            foreach ($logs as $tag => $log) {
                $detail[] = "[{$tag}] " . substr((string) file_get_contents($log), 0, 300);
            }
            throw new RuntimeException(
                'both applies must succeed (deadlock would abort one): ' . implode(' | ', $detail)
            );
        }

        $enrolments = (int) $pdo->query(
            "SELECT count(*) FROM enrolments WHERE email LIKE 'conc%@example.com'"
        )->fetchColumn();
        assert_eq(CONC_N, $enrolments, 'all 25 enrolments must exist exactly once');

        // The name tag lives on people (enrolments reference people by email).
        $rows = $pdo->query(
            "SELECT first_name FROM people WHERE email LIKE 'conc%@example.com'"
        )->fetchAll(PDO::FETCH_COLUMN);
        assert_eq(CONC_N, count($rows), 'all 25 people must exist exactly once');
        foreach (array_unique($rows) as $name) {
            assert_eq('New', $name, 'stale apply must not clobber the newer source');
        }
    } finally {
        foreach ($paths as $path) {
            @unlink($path);
        }
        foreach ($logs as $log) {
            @unlink($log);
        }
        $pdo->prepare("DELETE FROM import_runs WHERE file_name LIKE 'conc-%'")->execute();
        $pdo->prepare("DELETE FROM enrolments WHERE email LIKE 'conc%@example.com'")->execute();
        $pdo->prepare("DELETE FROM people WHERE email LIKE 'conc%@example.com'")->execute();
    }
});
