<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Domain\ImportException;

final class CsvReaderTest extends TestCase
{
    private const H = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private function read(string $contents): array
    {
        return iterator_to_array((new CsvReader($this->tmpFile($contents)))->rows(), false);
    }

    public function testHandlesBomSemicolonsReorderedHeaderExtraColumnsAndBlankLines(): void
    {
        $csv = "\xEF\xBB\xBF" . "Course Code;EMAIL;first_name;last_name;role;starts_at;ends_at;status;source_updated_at;notes\n"
            . "CS1;a@x.com;A;B;student;s;e;active;u;hello\n\n;;;;;;;;;\nCS2;b@x.com;C;D;teacher;s;e;active;u;\n";
        $rows = $this->read($csv);
        $this->assertSame(2, count($rows), 'blank and all-empty lines are not rows');
        $this->assertSame('a@x.com', $rows[0]->fields['email']);
        $this->assertSame('CS2', $rows[1]->fields['course_code']);
        $this->assertSame(2, $rows[1]->line, 'line numbers count data rows only');
    }

    public function testMalformedRowsAreFlaggedNotFatal(): void
    {
        $rows = $this->read(self::H . "\na@x.com,A,B\nb@x.com,A,B,C,student,s,e,active,u\n");
        $this->assertSame(true, $rows[0]->error !== null);
        $this->assertSame(null, $rows[1]->error);
    }

    public function testQuotedFieldsWithCommasAndNewlines(): void
    {
        $rows = $this->read(self::H . "\n" . 'a@x.com,"Smith, Jr","Line1' . "\n" . 'Line2",C,student,s,e,active,u' . "\n");
        $this->assertSame(1, count($rows));
        $this->assertSame("Line1\nLine2", $rows[0]->fields['last_name']);
    }

    public function testWindows1252BytesAreConvertedToUtf8(): void
    {
        $rows = $this->read(self::H . "\na@x.com,Jos\xE9,B,C,student,s,e,active,u\n");
        $this->assertSame('José', $rows[0]->fields['first_name']);
    }

    public function testFileLevelProblemsThrowClearErrors(): void
    {
        $this->assertThrows(ImportException::class, fn () => iterator_to_array((new CsvReader('/no/such/file.csv'))->rows()), 'Cannot read file');
        $this->assertThrows(ImportException::class, fn () => $this->read(''), 'empty');
        $this->assertThrows(ImportException::class, fn () => $this->read("email,first_name\na,b\n"), 'Missing required column(s): last_name');
        $this->assertThrows(ImportException::class, fn () => $this->read(self::H . ",email\n"), 'Duplicate');
    }
}