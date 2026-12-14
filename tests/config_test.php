<?php

declare(strict_types=1);

use EnrolmentSync\Config;

$valid = ['DB_HOST' => 'h', 'DB_PORT' => '5432', 'DB_USER' => 'u', 'DB_PASSWORD' => 'p', 'DB_NAME' => 'd'];

test('fromEnv reads all required keys', static function () use ($valid): void {
    $config = Config::fromEnv($valid);
    assert_eq('h', $config->host);
    assert_eq(5432, $config->port);
    assert_eq('d', $config->database);
    assert_eq('pgsql:host=h;port=5432;dbname=d', $config->dsn());
});

test('fromEnv rejects missing keys and names them', static function () use ($valid): void {
    // Empty string counts as missing. (unset() would not: fromEnv then falls
    // back to the real environment, which has DB_NAME set inside the container.)
    $valid['DB_NAME'] = '';
    assert_throws(RuntimeException::class, static fn () => Config::fromEnv($valid));
    try {
        Config::fromEnv($valid);
    } catch (RuntimeException $e) {
        assert_eq(true, str_contains($e->getMessage(), 'DB_NAME'));
    }
});

test('fromEnv rejects non-numeric port', static function () use ($valid): void {
    $valid['DB_PORT'] = 'abc';
    assert_throws(RuntimeException::class, static fn () => Config::fromEnv($valid));
});
