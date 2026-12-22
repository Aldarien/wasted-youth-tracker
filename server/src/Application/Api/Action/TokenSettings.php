<?php

namespace Zieren\WYT\Application\Api\Action;

use Zieren\WYT\Domain\Exception\InvalidSlotException;
use Zieren\WYT\Domain\Service\SlotParser;

/**
 * The setting keys a token may write, as the console forms offer them, and what each may hold.
 * The signed-in parent is not held to this.
 */
final class TokenSettings
{
    /** Setting actions and the scope of the keys they write. */
    private const SCOPE_OF_ACTION = [
        'setUserConfig' => 'user',
        'clearUserConfig' => 'user',
        'setGlobalConfig' => 'global',
        'clearGlobalConfig' => 'global',
        'setLimitConfig' => 'limit',
        'clearLimitConfig' => 'limit',
    ];

    /** Keys per child and global: key => minimum for a whole number, or the exact values allowed. */
    private const SHARED = [
        'sample_interval_seconds' => 5,
        'warn_seconds' => 0,
        'grace_period_seconds' => 0,
        'kill_after_seconds' => 0,
        'offline_grace_period_seconds' => 0,
        'only_allowed_sites' => ['true'],
        'only_allowed_apps' => ['true'],
        'time_up_action' => ['none', 'lock', 'logoff'],
        'return_action' => ['none', 'lock', 'logoff', 'shutdown'],
    ];

    private const GLOBAL_ONLY = ['unassigned_daily_minutes' => 0];

    private const LIMIT = ['minutes_day' => 0, 'times' => null];

    /** Upper bound of the whole-number keys: a typo and garbage guard, not a security control. */
    private const MAXIMUM = [
        'sample_interval_seconds' => 300,
        'warn_seconds' => 3600,
        'grace_period_seconds' => 3600,
        'kill_after_seconds' => 600,
        'offline_grace_period_seconds' => 3600,
        'unassigned_daily_minutes' => 1440,
        'minutes_day' => 1440,
    ];

    /** Actions that write a day's minutes: a token may not write more than a day of them. */
    private const MINUTE_ACTIONS = ['setActivityMinutes', 'setOverrideMinutes'];

    private const MAX_MINUTES_PER_DAY = 1440;

    /** Keys whose case-insensitive match is refused outright, so a differently cased spelling is no way round. */
    private const NEVER = '/^(retention\.|(block|allow|except)_(site|app)_)/i';

    public function __construct(private readonly SlotParser $slotParser)
    {
    }

    /** The scope (user, global or limit) of a setting action, or null when the action is not one. */
    public function scopeOf(string $action): ?string
    {
        return self::SCOPE_OF_ACTION[$action] ?? null;
    }

    /**
     * @param ?string $value null for the clear actions, which only need the key allowed
     * @throws ActionForbidden the key is not one a token may write
     * @throws \InvalidArgumentException the value does not fit the key
     */
    public function check(string $scope, string $key, ?string $value): void
    {
        $rule = $this->ruleFor($scope, $key);
        if ($value === null) {
            return;
        }
        if ($key === 'times') {
            $this->checkTimes($value);
        } elseif (is_int($rule)) {
            $this->checkWholeNumber($key, $value, $rule);
        } elseif (is_array($rule) && !in_array($value, $rule, true)) {
            throw new \InvalidArgumentException("Invalid value for $key: use " . implode(', ', $rule) . '.');
        }
    }

    /**
     * @param ?int $minutes null where the action allows none (clearing an activity's own minutes)
     * @throws \InvalidArgumentException a minute action is asked for more than a day
     */
    public function checkMinutes(string $action, ?int $minutes): void
    {
        if ($minutes !== null && in_array($action, self::MINUTE_ACTIONS, true) && $minutes > self::MAX_MINUTES_PER_DAY) {
            throw new \InvalidArgumentException('Invalid value for minutes: at most ' . self::MAX_MINUTES_PER_DAY . '.');
        }
    }

    /** @return int|list<string>|null the rule of an allowed key */
    private function ruleFor(string $scope, string $key): int|array|null
    {
        $allowed = match ($scope) {
            'user' => self::SHARED,
            'global' => self::SHARED + self::GLOBAL_ONLY,
            'limit' => self::LIMIT,
            default => [],
        };
        if (preg_match(self::NEVER, $key) === 1 || !array_key_exists($key, $allowed)) {
            throw new SettingForbidden($key);
        }
        return $allowed[$key];
    }

    /** A whole decimal number: digits only (no sign, space, decimal point or exponent), at most 9 of them,
     * within the key's minimum and maximum. */
    private function checkWholeNumber(string $key, string $value, int $minimum): void
    {
        $maximum = self::MAXIMUM[$key];
        if (preg_match('/^[0-9]{1,9}$/', $value) !== 1 || (int) $value < $minimum || (int) $value > $maximum) {
            throw new \InvalidArgumentException("Invalid value for $key: a whole number from $minimum to $maximum.");
        }
    }

    private function checkTimes(string $value): void
    {
        try {
            $this->slotParser->parse($value);
        } catch (InvalidSlotException $e) {
            throw new \InvalidArgumentException('Invalid value for times: ' . $e->getMessage(), 0, $e);
        }
    }
}
