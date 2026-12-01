<?php

namespace Zieren\WYT\Application\ViewModel;

/** One proposed rule: a friendly name, the regex, and the evidence behind it. */
final class RuleSuggestion
{
    /** @param list<string> $examples */
    public function __construct(
        public readonly string $name,
        public readonly string $pattern,
        public readonly int $seconds,
        public readonly int $titleCount,
        public readonly array $examples
    ) {
    }
}
