<?php

namespace Zieren\WYT\Application\Command;

/** A parent grants `$minutes` more minutes for the request raised as alert `$alertId`. */
final class ApproveTimeRequestCommand implements Command
{
    public function __construct(
        public readonly int $alertId,
        public readonly int $minutes
    ) {
    }
}
