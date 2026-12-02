<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Application\ValueObject\AccessRule;

/** Adds a site or app to the block or allow list of everyone (`userId` null) or of one child. */
final class AddAccessRuleCommand implements Command
{
    public function __construct(
        public readonly ?string $userId,
        public readonly AccessRule $rule
    ) {
    }
}
