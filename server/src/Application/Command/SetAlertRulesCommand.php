<?php

namespace Zieren\WYT\Application\Command;

final class SetAlertRulesCommand implements Command
{
    public function __construct(
        public readonly bool $limitReached,
        public readonly int $offlineMinutes,
        public readonly int $unclassifiedMinutes
    ) {
    }
}
