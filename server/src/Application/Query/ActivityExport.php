<?php

namespace Zieren\WYT\Application\Query;

use Generator;

/** A CSV export ready to be sent: its lines are produced only while they are read. */
final class ActivityExport
{
    /** @var Generator<int, string> */
    public readonly iterable $lines;

    /** @param Generator<int, string> $lines */
    public function __construct(
        public readonly string $fileName,
        iterable $lines
    ) {
        $this->lines = $lines;
    }
}
