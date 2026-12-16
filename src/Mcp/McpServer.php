<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Config;
use EnrolmentSync\Domain\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewStore;

/**
 * Minimal MCP server (JSON-RPC 2.0, newline-delimited, over stdio) exposing the import core:
 *   preview_import {path}          -> classifies the file, writes nothing, returns a token
 *   apply_import   {path, token}   -> refuses unless the token was issued by preview_import for the same file content
 */
final class McpServer
{
    private const PROTOCOL = '2025-06-18';
    private PreviewStore $previews;

    /** @param resource $in @param resource $out */
    public function __construct(Config $config, private $in = STDIN, private $out = STDOUT)
    {
        $this->previews = new PreviewStore($config, new ImportService($config));
    }

    public function serve(): void
    {
        while (($line = fgets($this->in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $msg = json_decode($line, true);
            if (!is_array($msg)) {
                $this->send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
                continue;
            }
            $response = $this->dispatch($msg);
            if ($response !== null) {
                $this->send($response);
            }
        }
    }

    /** @return array<string,mixed>|null null for notifications */
    public function dispatch(array $msg): ?array
    {
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        if (!array_key_exists('id', $msg)) {
            return null; // notification (e.g. notifications/initialized)
        }
        try {
            $result = match ($method) {
                'initialize' => [
                    'protocolVersion' => self::PROTOCOL,
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
                ],
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools()],
                'tools/call' => $this->callTool((string) ($msg['params']['name'] ?? ''), (array) ($msg['params']['arguments'] ?? [])),
                default => throw new ImportException('method_not_found', "Method not found: {$method}", 404),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (ImportException $e) {
            if ($e->errorCode === 'method_not_found') {
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => $e->getMessage()]];
            }
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->text(['error' => $e->errorCode, 'message' => $e->getMessage()], true)];
        } catch (\Throwable $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'Internal error: ' . $e->getMessage()]];
        }
    }

    private function tools(): array
    {
        $path = ['type' => 'string', 'description' => 'Absolute path of the enrolments CSV on the machine running this server.'];
        return [
            [
                'name' => 'preview_import',
                'description' => 'Classify every row of an enrolment CSV (create/update/unchanged/skip/conflict, with reason codes) without writing anything. Returns a summary, the first problem rows and a token required by apply_import. Look at the result before applying.',
                'inputSchema' => ['type' => 'object', 'properties' => ['path' => $path], 'required' => ['path']],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previously previewed CSV to the database. Fails unless `token` was issued by preview_import for this exact file content.',
                'inputSchema' => ['type' => 'object', 'properties' => ['path' => $path, 'token' => ['type' => 'string', 'description' => 'Token returned by preview_import.']], 'required' => ['path', 'token']],
            ],
        ];
    }

    private function callTool(string $name, array $args): array
    {
        $path = (string) ($args['path'] ?? '');
        if ($path === '') {
            return $this->text(['error' => 'bad_arguments', 'message' => '"path" is required.'], true);
        }
        if ($name === 'preview_import') {
            $res = $this->previews->create($path, basename($path));
            $sample = [];
            foreach (['conflict', 'skip', 'update'] as $action) {
                foreach ($this->previews->rows($res['token'], ['action' => $action], 0, 10)['rows'] as $r) {
                    unset($r['raw']);
                    $sample[] = $r;
                }
            }
            return $this->text([
                'token' => $res['token'],
                'summary' => $res['summary'],
                'rows_needing_attention_sample' => array_slice($sample, 0, 25),
                'next' => 'Review the summary, then call apply_import with the same path and this token.',
            ]);
        }
        if ($name === 'apply_import') {
            $token = (string) ($args['token'] ?? '');
            if ($token === '') {
                return $this->text(['error' => 'token_required', 'message' => 'apply_import requires the token returned by preview_import. Preview the file first.'], true);
            }
            $this->previews->assertTokenMatchesFile($token, $path);
            return $this->text(['applied' => true, 'summary' => $this->previews->apply($token)->toArray()]);
        }
        throw new ImportException('method_not_found', "Method not found: tools/call {$name}", 404);
    }

    private function text(array $payload, bool $isError = false): array
    {
        return [
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'isError' => $isError,
        ];
    }

    private function send(array $msg): void
    {
        fwrite($this->out, json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        fflush($this->out);
    }
}