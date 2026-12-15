<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Domain\ImportException;
use EnrolmentSync\Domain\RowValidator;

/**
 * Streams a CSV file one record at a time (constant memory).
 * Tolerates: UTF-8 BOM, , ; | or tab delimiters, any header order/case, extra columns,
 * CRLF/LF, blank lines, quoted multi-line fields, and Windows-1252 bytes.
 * "line" numbers count data records (header excluded, blank lines not counted).
 */
final class CsvReader
{
    /** @var list<string> */
    private array $header = [];

    public function __construct(private readonly string $path)
    {
    }

    /** @return list<string> normalised column names (available after rows() has started) */
    public function header(): array
    {
        return $this->header;
    }

    /** @return \Generator<int, CsvRow> */
    public function rows(): \Generator
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new ImportException('file_unreadable', "Cannot read file: {$this->path}", 400);
        }
        $h = @fopen($this->path, 'rb');
        if ($h === false) {
            throw new ImportException('file_unreadable', "Cannot open file: {$this->path}", 400);
        }
        try {
            $first = fgets($h);
            if ($first === false || trim($first) === '') {
                throw new ImportException('empty_file', 'The file is empty (no header row).');
            }
            $delimiter = $this->detectDelimiter($first);
            rewind($h);
            if (fread($h, 3) !== "\xEF\xBB\xBF") {
                rewind($h);
            }

            $raw = fgetcsv($h, 0, $delimiter, '"', '');
            $this->header = $this->normaliseHeader($raw ?: []);
            $width = count($this->header);

            $line = 0;
            while (($f = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
                if ($f === [null]) {
                    continue; // blank line
                }
                $f = array_map(static fn (?string $x): string => self::utf8((string) $x), $f);
                // drop trailing empty cells beyond the header (trailing delimiters from spreadsheets)
                while (count($f) > $width && end($f) === '') {
                    array_pop($f);
                }
                if (trim(implode('', $f)) === '') {
                    continue; // ",,,,," rows carry no data
                }
                $line++;
                $error = null;
                if (count($f) !== $width) {
                    $error = sprintf('expected %d columns but found %d (malformed row)', $width, count($f));
                    $f = array_slice(array_pad($f, $width, ''), 0, $width);
                }
                yield new CsvRow($line, array_combine($this->header, $f), $error);
            }
        } finally {
            fclose($h);
        }
    }

    private function detectDelimiter(string $headerLine): string
    {
        $best = ',';
        $max = 0;
        foreach ([',', ';', "\t", '|'] as $d) {
            $n = substr_count($headerLine, $d);
            if ($n > $max) {
                $max = $n;
                $best = $d;
            }
        }
        return $best;
    }

    /**
     * @param array<int,string|null> $raw
     * @return list<string>
     */
    private function normaliseHeader(array $raw): array
    {
        $names = [];
        foreach ($raw as $cell) {
            $n = strtolower(trim(self::utf8((string) $cell)));
            $names[] = preg_replace('/[\s\-]+/', '_', $n) ?? $n;
        }
        $dupes = array_keys(array_filter(array_count_values($names), static fn (int $c): bool => $c > 1));
        if ($dupes !== []) {
            throw new ImportException('bad_header', 'Duplicate column(s) in header: ' . implode(', ', $dupes));
        }
        $missing = array_values(array_diff(RowValidator::REQUIRED, $names));
        if ($missing !== []) {
            throw new ImportException('bad_header', 'Missing required column(s): ' . implode(', ', $missing));
        }
        return $names;
    }

    private static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
}