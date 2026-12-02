<?php

namespace Zieren\WYT\Application\Command;

/** Removes an entry (by its config key, e.g. `block_site_1a2b3c4d`) from the list of everyone or of one child. */
final class RemoveAccessRuleCommand implements Command
{
    public function __construct(
        public readonly ?string $userId,
        public readonly string $key
    ) {
    }
}
