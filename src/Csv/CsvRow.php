<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

final class CsvRow
{
    /**
     * @param array<string,string> $fields header-keyed values (padded/truncated if the row was malformed)
     * @param string|null $error set when the row is structurally broken (wrong column count)
     */
    public function __construct(
        public readonly int $line,
        public readonly array $fields,
        public readonly ?string $error = null,
    ) {
    }
}