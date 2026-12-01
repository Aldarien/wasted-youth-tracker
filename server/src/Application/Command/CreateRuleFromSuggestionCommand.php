<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;

/** P4-5.2: creates an app group plus a title rule from a suggested (or edited) regex. */
final class CreateRuleFromSuggestionCommand implements Command
{
    public function __construct(
        public readonly ClassName $className,
        public readonly int $priority,
        public readonly WindowTitlePattern $pattern,
        public readonly ?int $limitId = null
    ) {
        // Sanity check only; \x01 as delimiter so the pattern needs no escaping of "/".
        if (@preg_match("\x01" . $pattern->value . "\x01", '') === false) {
            throw new InvalidArgumentException('The title pattern is not a valid regular expression.');
        }
    }
}
