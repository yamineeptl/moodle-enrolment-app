<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Config;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportException;

/**
 * Keeps an uploaded file plus its preview result on disk under an unguessable token.
 * An apply must quote a token that was issued by a preview of that same file, so nobody can
 * apply a file nobody has looked at. Shared by the HTTP API and the MCP server.
 *
 * Layout: <storage>/previews/<token>/{source.csv, rows.ndjson, meta.json}
 * rows.ndjson holds one JSON object per row (full detail, incl. the original values of rejected rows).
 */
final class PreviewStore
{
    public function __construct(private readonly Config $config, private readonly ImportService $service)
    {
    }

    /** @return array{token:string,summary:array,file_sha256:string} */
    public function create(string $sourcePath, string $originalName = 'upload.csv'): array
    {
        $this->purgeExpired();
        $token = bin2hex(random_bytes(16));
        $dir = $this->dir($token);
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ImportException('storage_error', 'Cannot write to the storage directory: ' . $this->root(), 500);
        }
        try {
            if (!@copy($sourcePath, $dir . '/source.csv')) {
                throw new ImportException('file_unreadable', "Cannot read file: {$sourcePath}", 400);
            }
            $out = fopen($dir . '/rows.ndjson', 'wb');
            $summary = $this->service->preview($dir . '/source.csv', static function (RowResult $r) use ($out): void {
                fwrite($out, json_encode($r->detail(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
            });
            fclose($out);
            $sha = hash_file('sha256', $dir . '/source.csv');
            $meta = ['created_at' => time(), 'file_sha256' => $sha, 'original_name' => $originalName, 'summary' => $summary->toArray(), 'applied' => null];
            file_put_contents($dir . '/meta.json', json_encode($meta, JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            $this->remove($dir);
            throw $e;
        }
        return ['token' => $token, 'summary' => $summary->toArray(), 'file_sha256' => $sha];
    }

    /** @return array{created_at:int,file_sha256:string,original_name:string,summary:array,applied:?array} */
    public function meta(string $token): array
    {
        $file = $this->dir($token) . '/meta.json';
        $meta = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($meta)) {
            throw new ImportException('unknown_token', 'Unknown preview token. Preview the file first.', 404);
        }
        if (time() - $meta['created_at'] > $this->config->previewTtl) {
            $this->remove($this->dir($token));
            throw new ImportException('token_expired', 'This preview has expired. Preview the file again.', 410);
        }
        return $meta;
    }

    /** Throws unless $token was issued for exactly the content of $path. */
    public function assertTokenMatchesFile(string $token, string $path): void
    {
        $meta = $this->meta($token);
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportException('file_unreadable', "Cannot read file: {$path}", 400);
        }
        if (!hash_equals($meta['file_sha256'], (string) hash_file('sha256', $path))) {
            throw new ImportException('token_mismatch', 'The preview token was issued for a different file (or the file changed since it was previewed). Preview it again.', 409);
        }
    }

    /** Applies the exact bytes that were previewed. */
    public function apply(string $token): Summary
    {
        $meta = $this->meta($token);
        $dir = $this->dir($token);
        $summary = $this->service->apply($dir . '/source.csv', static function (RowResult $r): void {
        });
        $meta['applied'] = ['at' => time(), 'summary' => $summary->toArray()];
        file_put_contents($dir . '/meta.json', json_encode($meta, JSON_THROW_ON_ERROR));
        return $summary;
    }

    /**
     * Filtered, paged rows. Filtering is a cheap substring test on the raw JSON line; only the page is decoded.
     * @param array{action?:string,reason?:string,q?:string} $filter
     * @return array{total:int,rows:list<array>}
     */
    public function rows(string $token, array $filter, int $offset, int $limit): array
    {
        $this->meta($token);
        $needles = [];
        foreach (['action', 'reason'] as $k) {
            if (($filter[$k] ?? '') !== '') {
                $needles[] = '"' . $k . '":' . json_encode($filter[$k]);
            }
        }
        $q = mb_strtolower((string) ($filter['q'] ?? ''));
        $h = fopen($this->dir($token) . '/rows.ndjson', 'rb');
        $total = 0;
        $rows = [];
        while (($line = fgets($h)) !== false) {
            foreach ($needles as $n) {
                if (!str_contains($line, $n)) {
                    continue 2;
                }
            }
            if ($q !== '' && !str_contains(mb_strtolower($line), $q)) {
                continue;
            }
            if ($total >= $offset && count($rows) < $limit) {
                $r = json_decode($line, true);
                $r['changes'] = (object) ($r['changes'] ?? []); // keep {} an object for API clients
                $rows[] = $r;
            }
            $total++;
        }
        fclose($h);
        return ['total' => $total, 'rows' => $rows];
    }

    /** Streams rejects.csv: every skipped/conflicting row with its reason and original values. */
    public function streamRejects(string $token, $out): void
    {
        $this->meta($token);
        $h = fopen($this->dir($token) . '/rows.ndjson', 'rb');
        $columns = null;
        $base = ['line', 'action', 'reason', 'message'];
        $write = static function (array $cols) use ($out): void {
            fputcsv($out, $cols, ',', '"', '');
        };
        while (($line = fgets($h)) !== false) {
            if (!str_contains($line, '"action":"skip"') && !str_contains($line, '"action":"conflict"')) {
                continue;
            }
            $r = json_decode($line, true);
            if (!in_array($r['action'], [Action::Skip->value, Action::Conflict->value], true)) {
                continue;
            }
            $raw = $r['raw'] ?? [];
            if ($columns === null) {
                $columns = array_keys($raw);
                $write(array_merge($base, $columns));
            }
            $write(array_merge([$r['line'], $r['action'], $r['reason'], $r['message']], array_map(static fn (string $c): string => (string) ($raw[$c] ?? ''), $columns)));
        }
        if ($columns === null) {
            $write($base);
        }
        fclose($h);
    }

    private function root(): string
    {
        return $this->config->storageDir . '/previews';
    }

    private function dir(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new ImportException('unknown_token', 'Unknown preview token. Preview the file first.', 404);
        }
        return $this->root() . '/' . $token;
    }

    private function purgeExpired(): void
    {
        foreach (glob($this->root() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - $this->config->previewTtl * 2) {
                $this->remove($d);
            }
        }
    }

    private function remove(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}