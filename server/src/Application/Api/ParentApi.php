<?php

namespace Zieren\WYT\Application\Api;

/**
 * What a parent can ask of the server through the API. The answers are plain data, ready to be
 * encoded as JSON (snake_case keys, Unix seconds, durations in seconds).
 */
interface ParentApi
{
    /** @return array<string, mixed> today at a glance: every child and what needs attention */
    public function overview(): array;

    /** @return array<string, mixed>|null one child, null when there is no such child */
    public function child(string $id, int $historyPage): ?array;

    /** @return array<string, mixed> recent, not yet sorted and per site activity */
    public function activity(): array;

    /** @return array<string, mixed> the activities, their patterns and the limits they count against */
    public function activities(): array;

    /** @return array<string, mixed> the settings that apply to everyone */
    public function settings(): array;

    /** @return array<string, mixed> the PCs, their Windows accounts and the installer on offer */
    public function devices(): array;

    /** @return array<string, mixed> open alerts and the rules that raise them */
    public function alerts(): array;

    /** @return array<string, mixed> time per child and day; null days means the default window */
    public function trends(?int $days): array;

    /** @return array<string, mixed> the weekly report */
    public function report(): array;

    /** @return array<string, mixed> the rules proposed from unclassified window titles */
    public function suggestions(): array;

    /** @return array<string, mixed> the latest parent actions */
    public function audit(): array;
}
