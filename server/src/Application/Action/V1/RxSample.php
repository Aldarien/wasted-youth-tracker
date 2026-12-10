<?php

namespace Zieren\WYT\Application\Action\V1;

use Zieren\WYT\Domain\ValueObject\WindowSource;

/**
 * One timestamped sample of a /v1/rx batch: the windows that were open at `$ts`.
 */
final class RxSample
{
    /**
     * @param string[] $titles
     * @param (string|null)[] $hostnames
     * @param list<WindowSource> $sources
     */
    public function __construct(
        public readonly int $ts,
        public readonly array $titles,
        public readonly array $hostnames,
        public readonly array $sources
    ) {
    }
}
