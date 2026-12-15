<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\RowResult;
use EnrolmentSync\Import\Summary;

/**
 * Exit codes: 0 success (rows may still have been rejected - see the report), 2 bad usage,
 * 3 file problem (missing/unreadable/empty/bad header), 4 database problem, 5 another import running.
 */
final class Cli
{
    public const USAGE = <<<'TXT'
Usage:
  php bin/sync import --file <csv> [--dry-run] [--format=json|text]
  php bin/sync create-schema
  php bin/sync help

Options (import):
  --file <csv>        CSV file to import (required)
  --dry-run           classify rows and print the preview; the database is not modified
  --format=json|text  output format (default: text). json prints {"rows":[{"line","action","reason"}]}

Database settings come from DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD.

TXT;

    /** @param resource $out @param resource $err */
    public function __construct(private readonly Config $config, private $out = STDOUT, private $err = STDERR)
    {
    }

    /** @param list<string> $argv arguments after the script name */
    public function run(array $argv): int
    {
        $command = $argv[0] ?? 'help';
        try {
            return match ($command) {
                'import' => $this->import(array_slice($argv, 1)),
                'create-schema' => $this->createSchema(array_slice($argv, 1)),
                'help', '--help', '-h' => $this->print($this->out, self::USAGE, 0),
                default => $this->usageError("Unknown command \"{$command}\"."),
            };
        } catch (ImportException $e) {
            fwrite($this->err, "Error: {$e->getMessage()}\n");
            return match (true) {
                in_array($e->errorCode, ['file_unreadable', 'empty_file', 'bad_header'], true) => 3,
                $e->errorCode === 'import_in_progress' => 5,
                default => 4,
            };
        }
    }

    private function createSchema(array $args): int
    {
        if ($args !== []) {
            return $this->usageError('create-schema takes no arguments.');
        }
        (new ImportService($this->config))->createSchema();
        fwrite($this->out, "Schema is ready.\n");
        return 0;
    }

    /** @param list<string> $args */
    private function import(array $args): int
    {
        $file = null;
        $dry = false;
        $format = 'text';
        for ($i = 0; $i < count($args); $i++) {
            $a = $args[$i];
            if ($a === '--dry-run') {
                $dry = true;
            } elseif ($a === '--file' || $a === '--format') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return $this->usageError("Option {$a} needs a value.");
                }
                ${$a === '--file' ? 'file' : 'format'} = $args[++$i];
            } elseif (str_starts_with($a, '--file=')) {
                $file = substr($a, 7);
            } elseif (str_starts_with($a, '--format=')) {
                $format = substr($a, 9);
            } else {
                return $this->usageError("Unknown argument \"{$a}\".");
            }
        }
        if ($file === null || $file === '') {
            return $this->usageError('--file is required.');
        }
        if (!in_array($format, ['json', 'text'], true)) {
            return $this->usageError("--format must be json or text, got \"{$format}\".");
        }

        $service = new ImportService($this->config);
        // Output goes to a temp stream first so a mid-run failure never leaves half a JSON document.
        $buf = fopen('php://temp/maxmemory:1048576', 'w+b');
        $first = true;
        if ($format === 'json') {
            fwrite($buf, '{"rows":[');
            $sink = static function (RowResult $r) use ($buf, &$first): void {
                fwrite($buf, ($first ? '' : ',') . json_encode($r->brief(), JSON_THROW_ON_ERROR));
                $first = false;
            };
        } else {
            $sink = static function (RowResult $r) use ($buf): void {
                if ($r->action === Action::Unchanged) {
                    return;
                }
                $extra = $r->message !== '' ? " - {$r->message}" : '';
                if ($r->changes !== []) {
                    $extra .= ' [' . implode(', ', array_map(
                        static fn (string $f, array $c): string => sprintf('%s: %s -> %s', $f, $c[0], $c[1]),
                        array_keys($r->changes),
                        $r->changes
                    )) . ']';
                }
                fwrite($buf, sprintf("line %d: %s (%s) %s %s%s\n", $r->line, $r->action->value, $r->reason->value, $r->email, $r->course, $extra));
            };
        }

        $summary = $dry ? $service->preview($file, $sink) : $service->apply($file, $sink);

        if ($format === 'json') {
            fwrite($buf, "]}\n");
        }
        rewind($buf);
        stream_copy_to_stream($buf, $this->out);
        fclose($buf);

        foreach ($summary->warnings as $w) {
            fwrite($this->err, "Warning: {$w}\n");
        }
        fwrite($format === 'json' ? $this->err : $this->out, $this->summaryText($summary, $dry));
        return 0;
    }

    private function summaryText(Summary $s, bool $dry): string
    {
        $parts = [];
        foreach ($s->actions as $action => $n) {
            $parts[] = "{$n} {$action}";
        }
        return sprintf("%s: %d rows - %s\n", $dry ? 'Dry run (nothing written)' : 'Import complete', $s->total, implode(', ', $parts));
    }

    private function usageError(string $msg): int
    {
        fwrite($this->err, "Error: {$msg}\n\n" . self::USAGE);
        return 2;
    }

    /** @param resource $stream */
    private function print($stream, string $text, int $code): int
    {
        fwrite($stream, $text);
        return $code;
    }
}