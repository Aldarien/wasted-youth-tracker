<?php

namespace Zieren\WYT\Domain\Audit;

/** Write side of the parent activity log. */
interface AuditLogger
{
    public function record(?int $parentId, string $action, string $subject, string $detail, int $at, ?int $tokenId = null): void;
}
