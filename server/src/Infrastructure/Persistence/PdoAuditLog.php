<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Audit\AuditEntry;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Audit\AuditLogQuery;

class PdoAuditLog implements AuditLogger, AuditLogQuery
{
    private const MAX_SUBJECT = 255;
    private const MAX_DETAIL = 4000;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function record(?int $parentId, string $action, string $subject, string $detail, int $at, ?int $tokenId = null): void
    {
        $this->connection->insert('audit_log', [
            'parent_id' => $parentId,
            'token_id' => $tokenId,
            'action' => mb_substr($action, 0, 64),
            'subject' => mb_substr($subject, 0, self::MAX_SUBJECT),
            'detail' => mb_substr($detail, 0, self::MAX_DETAIL),
            'created_at' => $at,
        ]);
    }

    public function latest(int $limit): array
    {
        $rows = $this->connection->query(
            'SELECT a.id, a.parent_id, a.action, a.subject, a.detail, a.created_at, p.username, '
            . 't.name AS token_name '
            . 'FROM audit_log a LEFT JOIN parents p ON p.id = a.parent_id '
            . 'LEFT JOIN parent_tokens t ON t.id = a.token_id '
            . 'ORDER BY a.id DESC LIMIT %i',
            max(1, $limit)
        );
        return array_map(static fn (array $row): AuditEntry => new AuditEntry(
            (int) $row['id'],
            $row['parent_id'] === null ? null : (int) $row['parent_id'],
            (string) $row['action'],
            (string) $row['subject'],
            (string) $row['detail'],
            (int) $row['created_at'],
            $row['username'] === null ? null : (string) $row['username'],
            $row['token_name'] === null ? null : (string) $row['token_name']
        ), $rows);
    }
}
