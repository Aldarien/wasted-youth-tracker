<?php

namespace Zieren\WYT\Application\Command;

/** "N more minutes today" on one limit of a child; today comes from the server's clock. */
final class GrantMinutesCommand implements Command
{
    public function __construct(
        public readonly string $userId,
        public readonly int $limitId,
        public readonly int $minutes
    ) {
    }
}
