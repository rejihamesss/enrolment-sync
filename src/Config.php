<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;
use RuntimeException;

/**
 * Database connection settings. Always read from the environment, never hard-coded.
 */
final class Config
{
    public const REQUIRED_KEYS = ['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASSWORD', 'DB_NAME'];

    /** @param array<string, string> $env */
    private function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $database,
        public readonly string $user,
        public readonly string $password,
    ) {
    }

    /**
     * @param array<string, string>|null $env  Explicit values (for tests); falls back to the real environment.
     */
    public static function fromEnv(?array $env = null): self
    {
        $env = $env ?? [];
        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $env)) {
                $value = getenv($key);
                if ($value !== false) {
                    $env[$key] = $value;
                }
            }
        }

        $missing = array_values(array_filter(
            self::REQUIRED_KEYS,
            static fn (string $key): bool => !isset($env[$key]) || $env[$key] === '',
        ));
        if ($missing !== []) {
            throw new RuntimeException(
                'Missing configuration: ' . implode(', ', $missing) . ' (see .env.example)'
            );
        }
        if (!ctype_digit((string) $env['DB_PORT'])) {
            throw new RuntimeException('DB_PORT must be numeric, got "' . $env['DB_PORT'] . '"');
        }

        return new self(
            (string) $env['DB_HOST'],
            (int) $env['DB_PORT'],
            (string) $env['DB_NAME'],
            (string) $env['DB_USER'],
            (string) $env['DB_PASSWORD'],
        );
    }

    public function dsn(): string
    {
        return sprintf('pgsql:host=%s;port=%d;dbname=%s', $this->host, $this->port, $this->database);
    }

    public function connect(): PDO
    {
        $pdo = new PDO($this->dsn(), $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // All timestamps are stored and compared in UTC.
        $pdo->exec("SET timezone TO 'UTC'");

        return $pdo;
    }
}
