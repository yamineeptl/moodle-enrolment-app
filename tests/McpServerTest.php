<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Mcp\McpServer;

final class McpServerTest extends DbTestCase
{
    private function call(McpServer $s, string $tool, array $args): array
    {
        $r = $s->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
        return ['isError' => $r['result']['isError'], 'body' => json_decode($r['result']['content'][0]['text'], true)];
    }

    public function testApplyRefusesWithoutAValidTokenAndWorksAfterPreview(): void
    {
        $dir = sys_get_temp_dir() . '/enr-mcp-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $cfg = new \EnrolmentSync\Config($this->config->dbHost, $this->config->dbPort, $this->config->dbName, $this->config->dbUser, $this->config->dbPassword, $dir, 5000, 3600);
        $s = new McpServer($cfg);
        $f = $this->tmpFile(self::csv(self::row(), self::row(['email' => 'bad'])));

        $tools = $s->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $this->assertSame(['preview_import', 'apply_import'], array_column($tools['result']['tools'], 'name'));

        $r = $this->call($s, 'apply_import', ['path' => $f]);
        $this->assertSame(true, $r['isError']);
        $this->assertSame('token_required', $r['body']['error']);
        $r = $this->call($s, 'apply_import', ['path' => $f, 'token' => 'ffffffffffffffffffffffffffffffff']);
        $this->assertSame('unknown_token', $r['body']['error']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());

        $p = $this->call($s, 'preview_import', ['path' => $f]);
        $this->assertSame(false, $p['isError']);
        $this->assertSame(1, $p['body']['summary']['actions']['create']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn(), 'preview writes nothing');

        $other = $this->tmpFile(self::csv(self::row(['email' => 'other@example.com'])));
        $this->assertSame('token_mismatch', $this->call($s, 'apply_import', ['path' => $other, 'token' => $p['body']['token']])['body']['error']);

        $a = $this->call($s, 'apply_import', ['path' => $f, 'token' => $p['body']['token']]);
        $this->assertSame(false, $a['isError']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }
}   