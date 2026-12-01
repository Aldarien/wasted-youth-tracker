<?php

namespace Zieren\WYT\Application\Command;

/**
 * Sets how many days of activity/logs to keep. Null clears the policy (keep everything).
 */
final class SetRetentionCommand implements Command
{
    public function __construct(public readonly ?int $days)
    {
    }
}
