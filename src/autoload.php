<?php

declare(strict_types=1);

// Minimal PSR-4 autoloader for the EnrolmentSync\ namespace. No Composer needed.
spl_autoload_register(static function (string $class): void {
    $prefix = 'EnrolmentSync\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
