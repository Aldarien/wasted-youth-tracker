<?php

namespace Zieren\WYT\Domain\Audit;

/** One recorded parent action. parentId is null when no parent was signed in (AUTH_MODE=proxy). */
final class AuditEntry
{
    public function __construct(
        public readonly ?int $id,
        public readonly ?int $parentId,
        public readonly string $action,
        public readonly string $subject,
        public readonly string $detail,
        public readonly int $createdAt,
        public readonly ?string $parentName = null
    ) {
    }
}
