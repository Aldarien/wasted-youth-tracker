<?php

namespace Zieren\WYT\Domain;

/**
 * Client settings defaults served by /v1/config (docs/client-behavior.md CB-001, CB-002).
 * The AutoHotkey client hard-coded these; they now live on the server.
 */
final class ClientDefaults
{
    public const SAMPLE_INTERVAL_SECONDS = 15;
    public const GRACE_PERIOD_SECONDS = 30;
    public const KILL_AFTER_SECONDS = 10;
    public const OFFLINE_GRACE_PERIOD_SECONDS = 60;
    /** Replaces the constant 300 in the AutoHotkey client. */
    public const WARN_SECONDS = 300;

    /**
     * Daily allowance for an account no parent has decided about yet (`global_config` key
     * `unassigned_daily_minutes`). Conservative on purpose: a new account gets half an hour a day
     * until a parent maps it to a child or marks it untracked. 0 means no time at all.
     */
    public const UNASSIGNED_DAILY_MINUTES_KEY = 'unassigned_daily_minutes';
    public const UNASSIGNED_DAILY_MINUTES = 30;

    /** @var string[] */
    public const IGNORE_PROCESSES = [
        'explorer.exe',
        'AutoHotkey.exe',
        'Wasted Youth Tracker.exe',
        'LogiOverlay.exe',
    ];

    /**
     * Setting key => default, in the order they are returned.
     *
     * @return array<string, int>
     */
    public static function settings(): array
    {
        return [
            'sample_interval_seconds' => self::SAMPLE_INTERVAL_SECONDS,
            'grace_period_seconds' => self::GRACE_PERIOD_SECONDS,
            'kill_after_seconds' => self::KILL_AFTER_SECONDS,
            'offline_grace_period_seconds' => self::OFFLINE_GRACE_PERIOD_SECONDS,
            'warn_seconds' => self::WARN_SECONDS,
        ];
    }
}
