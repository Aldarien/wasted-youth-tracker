<?php

namespace Zieren\WYT\Domain\Repository;

use Zieren\WYT\Domain\Alert\Alert;

interface AlertRepositoryInterface
{
    /**
     * Stores the alert unless one with the same condition key exists. Returns whether it is new.
     */
    public function raise(Alert $alert): bool;

    /**
     * Alerts nobody has acknowledged, newest first.
     *
     * @return list<Alert>
     */
    public function unacknowledged(int $limit = 50): array;

    public function has(string $conditionKey): bool;

    public function acknowledge(int $id, int $now): void;

    public function acknowledgeAll(int $now): void;

    /**
     * Alerts created at or after $sinceTs and not yet emailed (oldest first).
     *
     * @return list<Alert>
     */
    public function pendingEmail(int $sinceTs, int $limit = 50): array;

    /** @param list<int> $ids */
    public function markEmailed(array $ids, int $now): void;

    /**
     * Alerts created at or after $sinceTs and not yet pushed to ntfy (NEWEST first).
     *
     * @return list<Alert>
     */
    public function pendingPush(int $sinceTs, int $limit = 50): array;

    /** @param list<int> $ids */
    public function markPushed(array $ids, int $now): void;

    /** Deletes acknowledged alerts older than the cutoff. */
    public function pruneAcknowledgedBefore(int $cutoff): void;
}
