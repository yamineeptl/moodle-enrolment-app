<?php

declare(strict_types=1);

namespace Tests;

/** Tiny assertion base class so the suite runs with zero dependencies (`php tests/run.php`). */
abstract class TestCase
{
    public function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . 'expected ' . var_export($expected, true) . ' but got ' . var_export($actual, true));
        }
    }

    public function assertTrue(mixed $actual, string $msg = ''): void
    {
        $this->assertSame(true, $actual, $msg);
    }

    public function assertContains(string $needle, string $haystack, string $msg = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . "'{$haystack}' does not contain '{$needle}'");
        }
    }

    /** @param class-string<\Throwable> $class */
    public function assertThrows(string $class, callable $fn, ?string $messagePart = null): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new AssertionFailed("expected {$class} but got " . get_class($e) . ': ' . $e->getMessage());
            }
            if ($messagePart !== null) {
                $this->assertContains($messagePart, $e->getMessage());
            }
            return $e;
        }
        throw new AssertionFailed("expected {$class} to be thrown");
    }

    public function skip(string $why): never
    {
        throw new SkipTest($why);
    }

    public function setUp(): void
    {
    }

    protected function tmpFile(string $contents, string $suffix = '.csv'): string
    {
        $p = tempnam(sys_get_temp_dir(), 'enr') . $suffix;
        file_put_contents($p, $contents);
        register_shutdown_function(static fn () => @unlink($p));
        return $p;
    }
}