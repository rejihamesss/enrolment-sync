<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\ApplyEngine;
use EnrolmentSync\Import\DiffEngine;
use PDO;
use RuntimeException;

/**
 * HTTP API handlers (blueprint 5). JSON only, except rejects.csv.
 * handle() touches no globals — public/index.php parses the request and
 * tests call this class directly.
 */
final class Api
{
    private const PAGE_SIZE = 50;
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'];

    /** @param string $uploadDir Where uploaded CSVs are kept so apply can re-read them. */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $uploadDir = __DIR__ . '/../../var/uploads',
    ) {
    }

    /**
     * @param array<string, string> $query
     * @param array{tmp: string, name: string}|null $upload Passed-in uploaded file (tmp is moved/copied by us).
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(string $method, string $path, array $query = [], ?array $upload = null): array
    {
        if ($method === 'GET' && $path === '/api/health') {
            return $this->json(200, ['status' => 'ok']);
        }
        if ($method === 'POST' && $path === '/api/imports') {
            return $this->createImport($upload);
        }
        if ($method === 'GET' && preg_match('#^/api/imports/(' . self::UUID . ')/lines$#', $path, $m) === 1) {
            return $this->lines($m[1], $query);
        }
        if ($method === 'POST' && preg_match('#^/api/imports/(' . self::UUID . ')/apply$#', $path, $m) === 1) {
            return $this->apply($m[1]);
        }
        if ($method === 'GET' && preg_match('#^/api/imports/(' . self::UUID . ')/rejects\.csv$#', $path, $m) === 1) {
            return $this->rejects($m[1]);
        }

        return $this->json(404, ['error' => "No route for {$method} {$path}"]);
    }

    /** POST /api/imports — stores the upload, classifies it, returns run id + counts. */
    private function createImport(?array $upload): array
    {
        if ($upload === null || $upload['tmp'] === '' || !is_file($upload['tmp'])) {
            return $this->json(400, ['error' => "Multipart upload requires the CSV in field 'file'"]);
        }
        if (!is_dir($this->uploadDir) && !mkdir($this->uploadDir, 0775, true) && !is_dir($this->uploadDir)) {
            throw new RuntimeException('Cannot create upload directory: ' . $this->uploadDir);
        }

        // shortcut: uploads are kept forever (apply needs them); add retention when disk matters.
        $tmp = tempnam($this->uploadDir, 'up-');
        if ($tmp === false || !copy($upload['tmp'], $tmp)) {
            if ($tmp !== false) {
                @unlink($tmp);
            }

            return $this->json(400, ['error' => 'Cannot store the uploaded file']);
        }

        $diff = new DiffEngine($this->pdo);
        $runId = $diff->startRun($tmp, $upload['name']);
        $stored = $this->uploadPath($runId);
        if (!rename($tmp, $stored)) {
            @unlink($tmp);

            return $this->json(500, ['error' => 'Cannot file the uploaded CSV']);
        }

        $counts = $diff->classify($runId, $stored);

        return $this->json(201, [
            'run_id' => $runId,
            'file_name' => basename($upload['name']),
            'counts' => $counts,
        ]);
    }

    /** GET /api/imports/{id}/lines?action=&page= — paginated preview. */
    private function lines(string $runId, array $query): array
    {
        if (!$this->runExists($runId)) {
            return $this->json(404, ['error' => "Unknown run: {$runId}"]);
        }
        if (($query['action'] ?? '') !== '' && !in_array($query['action'], self::ACTIONS, true)) {
            return $this->json(400, ['error' => 'action must be one of: ' . implode(', ', self::ACTIONS)]);
        }
        $page = (string) ($query['page'] ?? '1');
        if (!ctype_digit($page) || (int) $page < 1) {
            return $this->json(400, ['error' => 'page must be a positive integer']);
        }
        $page = (int) $page;

        $where = 'WHERE run_id = ?';
        $params = [$runId];
        if (($query['action'] ?? '') !== '') {
            $where .= ' AND action = ?';
            $params[] = $query['action'];
        }
        if (($query['reason'] ?? '') !== '') {
            $where .= ' AND reason = ?';
            $params[] = $query['reason'];
        }

        $stmt = $this->pdo->prepare("SELECT count(*) FROM import_lines {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "SELECT line, action, reason, email, course_code, role
             FROM import_lines {$where}
             ORDER BY line LIMIT " . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE)
        );
        $stmt->execute($params);
        $rows = array_map(
            static fn (array $r): array => [
                'line' => (int) $r['line'],
                'action' => $r['action'],
                'reason' => $r['reason'],
                'email' => $r['email'],
                'course_code' => $r['course_code'],
                'role' => $r['role'],
            ],
            $stmt->fetchAll()
        );

        return $this->json(200, [
            'run_id' => $runId,
            'page' => $page,
            'per_page' => self::PAGE_SIZE,
            'total' => $total,
            'pages' => (int) ceil($total / self::PAGE_SIZE),
            'rows' => $rows,
        ]);
    }

    /** POST /api/imports/{id}/apply — re-runs the diff under lock and upserts. */
    private function apply(string $runId): array
    {
        if (!$this->runExists($runId)) {
            return $this->json(404, ['error' => "Unknown run: {$runId}"]);
        }
        $file = $this->uploadPath($runId);
        if (!is_file($file)) {
            return $this->json(409, ['error' => "Stored CSV for run {$runId} is missing; upload the file again"]);
        }
        $diff = new DiffEngine($this->pdo);
        $counts = (new ApplyEngine($this->pdo, $diff))->apply($runId, $file);

        return $this->json(200, ['run_id' => $runId, 'counts' => $counts]);
    }

    /** GET /api/imports/{id}/rejects.csv — every skip/conflict row with its raw payload. */
    private function rejects(string $runId): array
    {
        if (!$this->runExists($runId)) {
            return $this->json(404, ['error' => "Unknown run: {$runId}"]);
        }
        $stmt = $this->pdo->prepare(
            "SELECT line, action, reason, payload FROM import_lines
             WHERE run_id = ? AND action IN ('skip', 'conflict') ORDER BY line"
        );
        $stmt->execute([$runId]);

        $rows = $stmt->fetchAll();

        // shortcut: buffers the whole CSV in memory; stream to php://output if rejects ever get huge.
        $payloads = [];
        $keys = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload'], true);
            $payload = is_array($payload) ? $payload : [];
            $payloads[] = $payload;
            foreach (array_keys($payload) as $key) {
                if (!in_array($key, $keys, true)) {
                    $keys[] = (string) $key;
                }
            }
        }

        $out = fopen('php://temp', 'r+');
        sort($keys); // jsonb does not preserve column order; sort so the header is stable
        // escape '' opts out of the PHP 8.4 deprecated default and silences the warning
        fputcsv($out, array_merge(['line', 'action', 'reason'], $keys), ',', '"', '');
        foreach ($rows as $i => $row) {
            $cells = [(int) $row['line'], $row['action'], $row['reason']];
            foreach ($keys as $key) {
                $cells[] = (string) ($payloads[$i][$key] ?? '');
            }
            fputcsv($out, $cells, ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="rejects-' . $runId . '.csv"',
            ],
            'body' => $csv,
        ];
    }

    private function runExists(string $runId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM import_runs WHERE id = ?');
        $stmt->execute([$runId]);

        return $stmt->fetchColumn() !== false;
    }

    private function uploadPath(string $runId): string
    {
        return $this->uploadDir . '/' . $runId . '.csv';
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function json(int $status, array $body): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }
}
