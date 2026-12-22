<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Application\ValueObject\Minutes;

/** Daily minutes of one child for one activity; null removes the activity's own limit. */
final class SetActivityMinutesCommand implements Command
{
    public function __construct(
        public readonly string $userId,
        public readonly int $classId,
        public readonly ?Minutes $minutes
    ) {
    }
}
