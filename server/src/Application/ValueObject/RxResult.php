<?php

namespace Zieren\WYT\Application\ValueObject;

use Zieren\WYT\Domain\ValueObject\ClassificationResult;
use Zieren\WYT\Domain\ValueObject\TimeLeft;

/**
 * Structured outcome of RxService::process(); both the legacy text and the v1 JSON responses
 * are rendered from it.
 */
final class RxResult
{
    /**
     * @param array<int, TimeLeft> $timeLeftByLimit keyed by limit id, ascending
     * @param array<int, string> $limitNames keyed by limit id
     * @param ClassificationResult[] $classifications one per reported window, same order
     */
    public function __construct(
        public readonly array $timeLeftByLimit,
        public readonly array $limitNames,
        public readonly array $classifications
    ) {
    }
}
