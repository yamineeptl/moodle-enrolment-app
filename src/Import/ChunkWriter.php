<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Write side: persists the create/update results of one planned chunk. */
interface ChunkWriter
{
    /** @param list<RowResult> $results only create/update results */
    public function write(array $results): void;
}