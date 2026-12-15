<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Schema;

const BIG_ROWS = 200000;

/** Streams a BIG_ROWS-row CSV to a temp file (never held in memory as an array). */
function bigCsv(string $path): string
{
    $fh = fopen($path, 'wb');
    fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
    for ($i = 1; $i <= BIG_ROWS; $i++) {
        fwrite($fh, sprintf(
            "big%d@example.com,First%d,Last%d,CS10%d,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
            $i, $i, $i, $i % 6
        ));
    }
    fclose($fh);

    return $path;
}

test('200k-row dry run completes under memory_limit=128M', static function (): void {
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);

    $path = bigCsv(tempnam(sys_get_temp_dir(), 'big-') . '.csv');
    $cmd = sprintf(
        'php -d memory_limit=128M %s import --file=%s --dry-run --format=json 2>&1',
        escapeshellarg(__DIR__ . '/../bin/sync'),
        escapeshellarg($path)
    );

    try {
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        $text = implode("\n", $out);

        assert_eq(0, $code, 'child import failed (OOM or fatal?): ' . substr($text, 0, 400));
        if (str_contains($text, 'Fatal error') || str_contains($text, 'Allowed memory')) {
            throw new RuntimeException('child hit a PHP fatal under 128M: ' . substr($text, 0, 400));
        }

        if (!str_contains($text, '"rows":[')) {
            throw new RuntimeException('child did not emit rows JSON: ' . substr($text, 0, 400));
        }
        // Counted with substr_count, not json_decode: decoding 200k rows here would
        // risk OOMing the test process itself, which is exactly what we are testing against.
        // Fresh big%@example.com space (cleaned below + unique prefix): everything is a create.
        assert_eq(BIG_ROWS, substr_count($text, '"action":"create"'), 'expected every row classified create');
        assert_contains('"line":' . BIG_ROWS, $text, 'row 200000 must be present in the output');
    } finally {
        @unlink($path);
        $pdo->prepare("DELETE FROM import_runs WHERE file_name LIKE 'big-%'")->execute();
    }
});
