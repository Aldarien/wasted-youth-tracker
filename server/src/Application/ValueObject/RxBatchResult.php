<?php

namespace Zieren\WYT\Application\ValueObject;

/**
 * Outcome of recording a /v1/rx batch for one child.
 */
final class RxBatchResult
{
    public function __construct(
        public readonly RxResult $result,
        public readonly int $accepted,
        public readonly int $skipped,
        public readonly bool $duplicate
    ) {
    }
}
