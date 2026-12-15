<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Schema;

const API_HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . "expected to find \"{$needle}\" in: {$haystack}");
    }
}

function apiPdo(): PDO
{
    $pdo = Config::fromEnv()->connect();
    Schema::migrate($pdo);

    return $pdo;
}

/** 3 valid rows + 2 rejects (bad email, missing field). */
function apiCsv(string $tag): string
{
    $rows = [];
    foreach (['one', 'two', 'three'] as $i => $who) {
        $rows[] = sprintf(
            'api%s%d@example.com,Api,%s,CS10%d,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            $tag, $i + 1, ucfirst($who), $i + 1
        );
    }
    $rows[] = 'not-an-email,Api,Bad,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00';
    $rows[] = ',Api,Missing,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00';

    $path = tempnam(sys_get_temp_dir(), 'api-') . '.csv';
    file_put_contents($path, API_HEADER . "\n" . implode("\n", $rows) . "\n");

    return $path;
}

function apiCleanup(PDO $pdo, string ...$runIds): void
{
    foreach ($runIds as $runId) {
        $pdo->prepare('DELETE FROM import_runs WHERE id = ?')->execute([$runId]);
    }
    $pdo->prepare("DELETE FROM enrolments WHERE email LIKE 'api%@example.com'")->execute();
    $pdo->prepare("DELETE FROM people WHERE email LIKE 'api%@example.com'")->execute();
}

test('API routes: health, 404s and upload validation', static function (): void {
    $api = new Api(apiPdo(), tempnam(sys_get_temp_dir(), 'apidir-'));

    $r = $api->handle('GET', '/api/health');
    assert_eq(200, $r['status']);
    assert_eq(['status' => 'ok'], json_decode($r['body'], true));

    assert_eq(404, $api->handle('GET', '/api/nope')['status']);
    assert_eq(404, $api->handle('POST', '/api/health')['status']);
    // No file in the request:
    assert_eq(400, $api->handle('POST', '/api/imports')['status']);
});

test('upload -> preview lines -> rejects.csv -> apply -> idempotent re-apply', static function (): void {
    $pdo = apiPdo();
    $uploadDir = sys_get_temp_dir() . '/api-uploads-' . getmypid();
    $api = new Api($pdo, $uploadDir);
    $csv = apiCsv('flow');
    $runId = null;
    try {
        $r = $api->handle('POST', '/api/imports', [], ['tmp' => $csv, 'name' => 'people.csv']);
        assert_eq(201, $r['status'], 'upload');
        $body = json_decode($r['body'], true);
        $runId = $body['run_id'];
        assert_eq('people.csv', $body['file_name']);
        assert_eq(3, $body['counts']['create'] ?? -1, 'preview create');
        assert_eq(2, $body['counts']['skip'] ?? -1, 'preview skip');
        assert_eq(1, count(glob($uploadDir . '/' . $runId . '.csv')) ?: [], 'file stored under run id');

        // Preview, paginated and filtered.
        $r = $api->handle('GET', "/api/imports/{$runId}/lines");
        $body = json_decode($r['body'], true);
        assert_eq(200, $r['status']);
        assert_eq(5, $body['total']);
        assert_eq(5, count($body['rows']));

        $r = $api->handle('GET', "/api/imports/{$runId}/lines", ['action' => 'skip', 'page' => '1']);
        assert_eq(200, $r['status'], 'skip filter status');
        $body = json_decode($r['body'], true);
        assert_eq(2, $body['total'], 'skip filter');

        $r = $api->handle('GET', "/api/imports/{$runId}/lines", ['action' => 'skip', 'reason' => 'invalid_email']);
        $body = json_decode($r['body'], true);
        assert_eq(1, $body['total'], 'reason filter');

        assert_eq(400, $api->handle('GET', "/api/imports/{$runId}/lines", ['action' => 'bogus'])['status']);
        assert_eq(400, $api->handle('GET', "/api/imports/{$runId}/lines", ['page' => '0'])['status']);
        assert_eq(404, $api->handle('GET', '/api/imports/00000000-0000-4000-8000-000000000000/lines')['status']);

        // rejects.csv carries line + reason + the raw row.
        $r = $api->handle('GET', "/api/imports/{$runId}/rejects.csv");
        assert_eq(200, $r['status']);
        assert_contains('text/csv', $r['headers']['Content-Type'] ?? '');
        assert_contains('rejects-', $r['headers']['Content-Disposition'] ?? '');
        assert_contains('invalid_email', $r['body']);
        assert_contains('missing_field', $r['body']);
        assert_contains("line,action,reason,course_code,email,ends_at", explode("\n", $r['body'])[0]);

        // Apply writes exactly the creates; re-applying is unchanged.
        $r = $api->handle('POST', "/api/imports/{$runId}/apply");
        assert_eq(200, $r['status'], 'apply status');
        $body = json_decode($r['body'], true);
        assert_eq(3, $body['counts']['create'] ?? -1, 'apply create');

        $stmt = $pdo->prepare("SELECT count(*) FROM enrolments WHERE email LIKE 'api%'");
        $stmt->execute();
        assert_eq(3, (int) $stmt->fetchColumn(), 'enrolment rows');

        $r = $api->handle('POST', "/api/imports/{$runId}/apply");
        $body = json_decode($r['body'], true);
        assert_eq(3, $body['counts']['unchanged'] ?? -1, 're-apply idempotent');
    } finally {
        if ($runId !== null) {
            apiCleanup($pdo, $runId);
        }
        foreach (glob($uploadDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($uploadDir);
        @unlink($csv);
    }
});

test('live server: health and multipart upload over real HTTP', static function (): void {
    $port = 8123;
    $proc = proc_open(
        sprintf('php -S 127.0.0.1:%d %s', $port, escapeshellarg(__DIR__ . '/../public/index.php')),
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('could not start php -S');
    }

    $base = "http://127.0.0.1:{$port}";
    $runId = null;
    try {
        // Wait for the server to accept connections.
        $up = false;
        for ($i = 0; $i < 50 && !$up; $i++) {
            $up = (bool) @file_get_contents($base . '/api/health');
            if (!$up) {
                usleep(100_000);
            }
        }
        if (!$up) {
            throw new RuntimeException('server never came up');
        }

        // Multipart POST, built by hand.
        $csv = apiCsv('live');
        $boundary = '----apitestboundary';
        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"live.csv\"\r\n"
            . "Content-Type: text/csv\r\n\r\n"
            . file_get_contents($csv)
            . "\r\n--{$boundary}--\r\n";
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: multipart/form-data; boundary={$boundary}\r\n",
                'content' => $body,
                'ignore_errors' => true,
            ],
        ]);
        $response = file_get_contents($base . '/api/imports', false, $context);
        @unlink($csv);

        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        assert_eq(201, $status, 'multipart upload status');
        $data = json_decode((string) $response, true);
        $runId = $data['run_id'] ?? null;
        assert_eq(3, $data['counts']['create'] ?? -1, 'live counts');
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        if ($runId !== null) {
            apiCleanup(apiPdo(), $runId);
            @unlink(__DIR__ . '/../var/uploads/' . $runId . '.csv');
        }
    }
});
