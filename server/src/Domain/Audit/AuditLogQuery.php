<?php

namespace Zieren\WYT\Domain\Audit;

/** Read side of the parent activity log. */
interface AuditLogQuery
{
    /** @return list<AuditEntry> newest first */
    public function latest(int $limit): array;
}
