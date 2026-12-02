<?php

namespace Zieren\WYT\Application\Service\Contract;

interface RuleFromActivityServiceInterface
{
    public function createRuleFromTitle(string $className, int $priority, string $title, ?int $limitId = null): int;

    /** Like createRuleFromTitle, but the regex is used as given (P4-5 suggestions). */
    public function createRuleFromPattern(string $className, int $priority, string $regex, ?int $limitId = null): int;

    public function blockTitle(string $userId, string $title): int;
}
