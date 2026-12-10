<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Application\ValueObject\SiteName;

final class AddSiteRuleCommand implements Command
{
    public function __construct(
        public readonly int $classId,
        public readonly SiteName $site
    ) {
    }
}
