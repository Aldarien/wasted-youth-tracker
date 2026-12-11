<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Domain\Security\TokenLevel;

/**
 * Issues a parent access token. The secret is not part of the command (commands are logged): the
 * handler leaves it in IssuedParentTokens. The name comes first so it is the audit subject.
 */
final class CreateParentTokenCommand implements Command
{
    public function __construct(
        public readonly string $name,
        public readonly TokenLevel $level,
        public readonly int $days,
        public readonly int $parentId
    ) {
    }
}
