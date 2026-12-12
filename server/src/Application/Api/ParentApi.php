<?php

namespace Zieren\WYT\Application\Api;

use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Query\ActivityExport;

/**
 * What a parent can ask of the server through the API. The answers are plain data, ready to be
 * encoded as JSON (snake_case keys, Unix seconds, durations in seconds).
 */
interface ParentApi
{
    /** @return array<string, mixed> today at a glance: every child and what needs attention */
    public function overview(): array;

    /** @return array<string, mixed> how far the first-run setup is: the first child, its Total limit and the daily minutes of that limit */
    public function setup(): array;

    /** @return array<string, mixed>|null one child, null when there is no such child */
    public function child(string $id, int $historyPage): ?array;

    /** @return array<string, mixed> recent, not yet sorted and per site activity */
    public function activity(): array;

    /** @return array<string, mixed> the activities, their patterns and every limit with whether they count against it */
    public function activities(): array;

    /** @return array<string, mixed> the settings that apply to everyone */
    public function settings(): array;

    /** @return array<string, mixed> the PCs, their Windows accounts and the installer on offer */
    public function devices(): array;

    /** @return array<string, mixed> open alerts and the rules that raise them */
    public function alerts(): array;

    /**
     * The open alerts alone, newest first, without the rules: what a banner needs. It has no HTTP route.
     *
     * @param int|null $limit at most this many; null and anything above the cap give the cap (AlertCaps::OPEN)
     * @return list<array{id: ?int, type: string, message: string, created_at: int}>
     */
    public function openAlerts(?int $limit = null): array;

    /** @return array<string, mixed> time per child and day; null days means the default window */
    public function trends(?int $days): array;

    /** @return array<string, mixed> the weekly report */
    public function report(): array;

    /** @return array<string, mixed> the rules proposed from unclassified window titles */
    public function suggestions(): array;

    /** @return array<string, mixed> the latest parent actions */
    public function audit(): array;

    /**
     * Which recent window titles a pattern would catch.
     *
     * @param array<array-key, mixed> $query mode, words and whole, or regex
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the pattern cannot be used
     */
    public function patternPreview(array $query): array;

    /** The reason a typed pattern cannot be used, or null when it can. */
    public function patternCheck(string $regex): ?string;

    /**
     * The activity history as CSV, noted in the audit log; null when there is no such child.
     * A null child means every child, null days the default window.
     */
    public function exportActivity(?string $childId, ?int $days, ?int $parentId): ?ActivityExport;

    /**
     * Runs one of the parent's actions, as the console button of that name would.
     *
     * @param array<array-key, mixed> $input the action's fields; unknown ones are ignored
     * @throws UnknownAction when there is no such action
     * @throws ActionForbidden when the caller's level does not allow it
     * @throws \InvalidArgumentException when a field is missing or not valid
     */
    public function perform(Caller $caller, string $action, array $input): void;

    /**
     * The actions the caller may run, with their fields.
     *
     * @return list<array{name: string, level: ?string, fields: list<array{name: string, type: string, required: bool}>}>
     */
    public function actions(Caller $caller): array;
}
