<?php

declare(strict_types=1);

// Tiny zero-dependency test runner: php tests/run.php (inside the api container).

require __DIR__ . '/../src/autoload.php';

$GLOBALS['__tests'] = ['pass' => 0, 'fail' => 0];

function test(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__tests']['pass']++;
        echo "PASS  {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['__tests']['fail']++;
        echo "FAIL  {$name}\n      " . $e->getMessage() . "\n";
    }
}

function assert_eq(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message !== '' ? $message . ': ' : '')
            . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assert_throws(string $class, callable $fn): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new RuntimeException('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException('expected ' . $class . ', nothing thrown');
}

foreach (glob(__DIR__ . '/*_test.php') ?: [] as $file) {
    require $file;
}

$t = $GLOBALS['__tests'];
echo "\n{$t['pass']} passed, {$t['fail']} failed\n";
exit($t['fail'] > 0 ? 1 : 0);
