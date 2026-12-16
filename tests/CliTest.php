<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Cli\Cli;

final class CliTest extends DbTestCase
{
    /** @return array{0:int,1:string,2:string} */
    private function run(array $args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new Cli($this->config, $out, $err))->run($args);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testJsonDryRunPrintsExactlyTheDocumentedShape(): void
    {
        $f = $this->tmpFile(self::csv(self::row(), self::row(['email' => 'bad'])));
        [$code, $out] = $this->run(['import', '--file', $f, '--dry-run', '--format=json']);
        $this->assertSame(0, $code);
        $this->assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,"action":"skip","reason":"invalid_email"}]}' . "\n", $out);
    }

    public function testBadArgumentsExitWithUsageError(): void
    {
        foreach ([['import'], ['import', '--file'], ['import', '--file', 'x', '--format=xml'], ['import', '--file', 'x', '--bogus'], ['frobnicate']] as $args) {
            [$code, , $err] = $this->run($args);
            $this->assertSame(2, $code, implode(' ', $args));
            $this->assertContains('Usage:', $err);
        }
    }

    public function testMissingFileAndBadHeaderAreReportedNotCrashes(): void
    {
        [$code, , $err] = $this->run(['import', '--file', '/nope.csv', '--dry-run']);
        $this->assertSame(3, $code);
        $this->assertContains('Cannot read file', $err);
        [$code, , $err] = $this->run(['import', '--file', $this->tmpFile("a,b\n1,2\n"), '--dry-run']);
        $this->assertSame(3, $code);
        $this->assertContains('Missing required column', $err);
    }

    public function testDryRunLeavesDatabaseUntouchedButImportWrites(): void
    {
        $f = $this->tmpFile(self::csv(self::row()));
        $this->run(['import', '--file', $f, '--dry-run']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        [$code] = $this->run(['import', '--file', $f]);
        $this->assertSame(0, $code);
        $this->assertSame(1, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }
}