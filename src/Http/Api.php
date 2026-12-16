<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Config;
use EnrolmentSync\Domain\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewStore;

/**
 * Small JSON API over the shared import core.
 *   GET  /api/health
 *   POST /api/previews                    multipart "file"  -> {token, summary}
 *   GET  /api/previews/{t}                                  -> {summary, applied, ...}
 *   GET  /api/previews/{t}/rows           ?action=&reason=&q=&offset=&limit=
 *   GET  /api/previews/{t}/rejects.csv
 *   POST /api/previews/{t}/apply                            -> {summary}
 */
final class Api
{
    private PreviewStore $previews;

    public function __construct(Config $config)
    {
        $this->previews = new PreviewStore($config, new ImportService($config));
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $files $_FILES
     */
    public function handle(string $method, string $path, array $query, array $files): void
    {
        try {
            $this->route($method, rtrim($path, '/') ?: '/', $query, $files);
        } catch (ImportException $e) {
            $this->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->httpStatus);
        } catch (\Throwable $e) {
            error_log('Unhandled: ' . $e);
            $this->json(['error' => ['code' => 'internal_error', 'message' => 'Unexpected server error.']], 500);
        }
    }

    private function route(string $method, string $path, array $query, array $files): void
    {
        if ($path === '/api/health' && $method === 'GET') {
            $this->json(['ok' => true]);
            return;
        }
        if ($path === '/api/previews' && $method === 'POST') {
            $this->json($this->createPreview($files), 201);
            return;
        }
        if (preg_match('#^/api/previews/([a-f0-9]+)(?:/(rows|rejects\.csv|apply))?$#', $path, $m)) {
            $token = $m[1];
            $sub = $m[2] ?? '';
            if ($sub === '' && $method === 'GET') {
                $meta = $this->previews->meta($token);
                $this->json(['token' => $token, 'file' => $meta['original_name'], 'summary' => $meta['summary'], 'applied' => $meta['applied']]);
                return;
            }
            if ($sub === 'rows' && $method === 'GET') {
                $limit = min(500, max(1, (int) ($query['limit'] ?? 100)));
                $this->json($this->previews->rows(
                    $token,
                    ['action' => (string) ($query['action'] ?? ''), 'reason' => (string) ($query['reason'] ?? ''), 'q' => (string) ($query['q'] ?? '')],
                    max(0, (int) ($query['offset'] ?? 0)),
                    $limit
                ));
                return;
            }
            if ($sub === 'rejects.csv' && $method === 'GET') {
                $this->previews->meta($token);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="rejects.csv"');
                $out = fopen('php://output', 'wb');
                $this->previews->streamRejects($token, $out);
                return;
            }
            if ($sub === 'apply' && $method === 'POST') {
                $this->json(['summary' => $this->previews->apply($token)->toArray()]);
                return;
            }
        }
        $this->json(['error' => ['code' => 'not_found', 'message' => 'No such endpoint.']], 404);
    }

    private function createPreview(array $files): array
    {
        $f = $files['file'] ?? null;
        if (!is_array($f) || is_array($f['error'] ?? [])) {
            throw new ImportException('no_file', 'Upload a CSV as multipart field "file".', 400);
        }
        $problem = match ($f['error']) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => ['file_too_large', 'The file exceeds the server upload limit.', 413],
            UPLOAD_ERR_NO_FILE => ['no_file', 'Upload a CSV as multipart field "file".', 400],
            default => ['upload_failed', 'The upload failed (code ' . $f['error'] . '). Try again.', 400],
        };
        if ($problem !== null) {
            throw new ImportException($problem[0], $problem[1], $problem[2]);
        }
        $res = $this->previews->create($f['tmp_name'], (string) ($f['name'] ?? 'upload.csv'));
        return ['token' => $res['token'], 'summary' => $res['summary']];
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }
}