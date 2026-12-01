<?php

namespace Zieren\WYT\Domain\Alert;

/**
 * Which conditions raise an alert, and their thresholds. Stored in the global config
 * (see AlertRuleKeys); 0 minutes switches a minutes-based rule off.
 */
final class AlertRules
{
    public const KEY_LIMIT_REACHED = 'alert_limit_reached';
    public const KEY_OFFLINE_MINUTES = 'alert_offline_minutes';
    public const KEY_UNCLASSIFIED_MINUTES = 'alert_unclassified_minutes';

    public const DEFAULT_OFFLINE_MINUTES = 60;
    public const DEFAULT_UNCLASSIFIED_MINUTES = 30;

    public function __construct(
        public readonly bool $limitReached = true,
        /** A device that was seen before and has been silent this long raises an alert; 0 = off. */
        public readonly int $offlineMinutes = self::DEFAULT_OFFLINE_MINUTES,
        /** Unclassified time of one child in one day that raises an alert; 0 = off. */
        public readonly int $unclassifiedMinutes = self::DEFAULT_UNCLASSIFIED_MINUTES
    ) {
        if ($offlineMinutes < 0 || $unclassifiedMinutes < 0) {
            throw new \InvalidArgumentException('Alert thresholds cannot be negative.');
        }
    }

    /** @param array<string, mixed> $globalConfig */
    public static function fromConfig(array $globalConfig): self
    {
        $int = static fn (string $key, int $default): int => isset($globalConfig[$key]) && is_numeric($globalConfig[$key])
            ? max(0, (int) $globalConfig[$key])
            : $default;
        return new self(
            ($globalConfig[self::KEY_LIMIT_REACHED] ?? '1') !== '0',
            $int(self::KEY_OFFLINE_MINUTES, self::DEFAULT_OFFLINE_MINUTES),
            $int(self::KEY_UNCLASSIFIED_MINUTES, self::DEFAULT_UNCLASSIFIED_MINUTES)
        );
    }
}
