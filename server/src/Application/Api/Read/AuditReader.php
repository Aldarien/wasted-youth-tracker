<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Domain\Audit\AuditEntry;
use Zieren\WYT\Domain\Audit\AuditLogQuery;

/** GET /audit: the latest parent actions, newest first. */
class AuditReader
{
    public function __construct(private readonly AuditLogQuery $auditLog)
    {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        return [
            'entries' => array_map(static fn (AuditEntry $entry): array => [
                'id' => $entry->id,
                'at' => $entry->createdAt,
                'action' => $entry->action,
                'subject' => $entry->subject,
                'detail' => $entry->detail,
                'parent' => $entry->parentName,
                'token' => $entry->tokenName,
            ], $this->auditLog->latest(50)),
        ];
    }
}
