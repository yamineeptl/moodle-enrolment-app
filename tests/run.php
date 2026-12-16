<?php

declare(strict_types=1);

// Usage: php tests/run.php [name-filter] [--fast]     (--fast skips the 200k-row memory test)
require __DIR__ . '/../src/autoload.php';
spl_autoload_register(static function (string $c): void {
    if (str_starts_with($c, 'Tests\\') && is_file($f = __DIR__ . '/' . substr($c, 6) . '.php')) {
        require $f;
    }
});

$filter = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--fast') {
        putenv('FAST=1');
    } else {
        $filter = $a;
    }
}

$pass = $fail = $skip = 0;
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    $class = 'Tests\\' . basename($file, '.php');
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test') || ($filter !== null && !str_contains("{$class}::{$method}", $filter))) {
            continue;
        }
        $t = new $class();
        try {
            $t->setUp();
            $t->$method();
            $pass++;
            echo "  ok    {$class}::{$method}\n";
        } catch (Tests\SkipTest $e) {
            $skip++;
            echo "  SKIP  {$class}::{$method} ({$e->getMessage()})\n";
        } catch (Throwable $e) {
            $fail++;
            echo "  FAIL  {$class}::{$method}\n        " . get_class($e) . ': ' . $e->getMessage() . "\n        at " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
    }
}
echo "\n{$pass} passed, {$fail} failed, {$skip} skipped\n";
exit($fail > 0 ? 1 : 0);