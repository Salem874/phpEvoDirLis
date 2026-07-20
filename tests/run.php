<?php

declare(strict_types=1);

/**
 * tests/run.php — dependency-free test harness (no PHPUnit, no Composer).
 *
 * Auto-discovers and requires every tests/test_*.php file; each such file
 * calls test($name, $fn) for each case it defines. Usage: php tests/run.php
 */

final class EvdirAssertionFailed extends \RuntimeException
{
}

$GLOBALS['__evdirTests'] = 0;
$GLOBALS['__evdirFails'] = 0;

function test(string $name, callable $fn): void
{
    $GLOBALS['__evdirTests']++;
    $n = $GLOBALS['__evdirTests'];

    try {
        $fn();
        echo "ok {$n} - {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['__evdirFails']++;
        echo "not ok {$n} - {$name}\n";
        echo '  ---' . "\n";
        echo '  message: ' . str_replace("\n", "\n  ", $e->getMessage()) . "\n";
        echo '  at: ' . $e->getFile() . ':' . $e->getLine() . "\n";
        echo '  ...' . "\n";
    }
}

function assert_true(mixed $cond, string $msg = ''): void
{
    if ($cond !== true) {
        throw new EvdirAssertionFailed($msg !== '' ? $msg : 'expected true, got ' . var_export($cond, true));
    }
}

function assert_false(mixed $cond, string $msg = ''): void
{
    if ($cond !== false) {
        throw new EvdirAssertionFailed($msg !== '' ? $msg : 'expected false, got ' . var_export($cond, true));
    }
}

function assert_eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        $detail = sprintf('expected %s, got %s', var_export($expected, true), var_export($actual, true));
        throw new EvdirAssertionFailed($msg !== '' ? "{$msg} — {$detail}" : $detail);
    }
}

function assert_null(mixed $v, string $msg = ''): void
{
    if ($v !== null) {
        throw new EvdirAssertionFailed($msg !== '' ? $msg : 'expected null, got ' . var_export($v, true));
    }
}

function assert_not_null(mixed $v, string $msg = ''): void
{
    if ($v === null) {
        throw new EvdirAssertionFailed($msg !== '' ? $msg : 'expected a non-null value');
    }
}

function assert_throws(callable $fn, string $exceptionClass = 'Throwable'): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $exceptionClass) {
            return;
        }
        throw new EvdirAssertionFailed("expected {$exceptionClass}, caught " . get_class($e) . ': ' . $e->getMessage());
    }
    throw new EvdirAssertionFailed("expected {$exceptionClass} to be thrown, but nothing was");
}

// ----- discover + run every tests/test_*.php -----
$testFiles = glob(__DIR__ . '/test_*.php') ?: [];
sort($testFiles);

foreach ($testFiles as $file) {
    require $file;
}

printf("\n1..%d\n# tests: %d, failed: %d\n", $GLOBALS['__evdirTests'], $GLOBALS['__evdirTests'], $GLOBALS['__evdirFails']);

exit($GLOBALS['__evdirFails'] > 0 ? 1 : 0);
