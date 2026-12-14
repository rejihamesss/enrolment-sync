<?php

declare(strict_types=1);

// Front controller: parses globals only; all logic lives in EnrolmentSync\Http\Api
// so the routes can be tested without a web server.

require __DIR__ . '/../src/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Http\Api;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));

$upload = null;
if (isset($_FILES['file']) && is_array($_FILES['file']) && is_uploaded_file((string) $_FILES['file']['tmp_name'])) {
    $upload = ['tmp' => (string) $_FILES['file']['tmp_name'], 'name' => (string) $_FILES['file']['name']];
}

try {
    $response = (new Api(Config::fromEnv()->connect()))->handle($method, $path, $_GET, $upload);
} catch (Throwable $e) {
    $response = [
        'status' => 500,
        'headers' => ['Content-Type' => 'application/json'],
        'body' => json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_SLASHES),
    ];
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
