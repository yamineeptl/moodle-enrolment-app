<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Domain\ImportException;
use EnrolmentSync\Import\PreviewStore;

final class PreviewStoreTest extends DbTestCase
{
    private PreviewStore $store;

    public function setUp(): void
    {
        parent::setUp();
        $dir = sys_get_temp_dir() . '/enr-store-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $cfg = new \EnrolmentSync\Config(
            $this->config->dbHost, $this->config->dbPort, $this->config->dbName, $this->config->dbUser,
            $this->config->dbPassword, $dir, 5000, 3600
        );
        $this->store = new PreviewStore($cfg, new \EnrolmentSync\Import\ImportService($cfg));
    }

    private function csvFile(): string
    {
        return $this->tmpFile(self::csv(self::row(), self::row(['email' => 'bad']), self::row(['email' => 'f@x.com', 'role' => 'teacher']), self::row(['email' => 'f@x.com', 'role' => 'assistant'])));
    }

    public function testApplyRequiresATokenIssuedForTheSameFile(): void
    {
        $f = $this->csvFile();
        $this->assertThrows(ImportException::class, fn () => $this->store->assertTokenMatchesFile('0123456789abcdef0123456789abcdef', $f), 'Unknown preview token');
        $this->assertThrows(ImportException::class, fn () => $this->store->meta('../../etc/passwd'), 'Unknown preview token');

        $token = $this->store->create($f)['token'];
        $this->store->assertTokenMatchesFile($token, $f);   // same file: fine

        $other = $this->tmpFile(self::csv(self::row(['email' => 'zzz@x.com'])));
        $this->assertThrows(ImportException::class, fn () => $this->store->assertTokenMatchesFile($token, $other), 'different file');
    }

    public function testPreviewWritesNothingAndApplyUsesThePreviewedBytes(): void
    {
        $f = $this->csvFile();
        $token = $this->store->create($f)['token'];
        $this->assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
        file_put_contents($f, self::csv(self::row(['email' => 'changed-after-preview@x.com'])));   // tampering has no effect
        $s = $this->store->apply($token);
        $this->assertSame(1, $s->actions['create']);
        $this->assertSame('a@example.com', $this->pdo->query('SELECT email FROM people')->fetchColumn());
    }

    public function testRowsAreFilterablePagedAndRejectsCsvListsEveryProblemRow(): void
    {
        $token = $this->store->create($this->csvFile())['token'];
        $all = $this->store->rows($token, [], 0, 2);
        $this->assertSame(4, $all['total']);
        $this->assertSame(2, count($all['rows']));
        $this->assertSame(2, $this->store->rows($token, ['action' => 'conflict'], 0, 10)['total']);
        $this->assertSame(1, $this->store->rows($token, ['reason' => 'invalid_email'], 0, 10)['total']);
        $this->assertSame(1, $this->store->rows($token, ['q' => 'BAD'], 0, 10)['total']);

        $h = fopen('php://memory', 'w+');
        $this->store->streamRejects($token, $h);
        rewind($h);
        $lines = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", (string) stream_get_contents($h))));
        $this->assertSame(['line', 'action', 'reason', 'message', 'email'], array_slice($lines[0], 0, 5));
        $this->assertSame(['2', '3', '4'], array_map(static fn (array $l): string => $l[0], array_slice($lines, 1)));
        $this->assertSame('bad', $lines[1][4], 'original, un-normalised value is kept so it can be fixed');
    }
}