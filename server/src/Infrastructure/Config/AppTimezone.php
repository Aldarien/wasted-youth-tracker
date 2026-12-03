<?php

namespace Zieren\WYT\Infrastructure\Config;

use DateTimeZone;
use RuntimeException;

/**
 * The time zone the whole application works in: every time shown in the console, the start of
 * "today" for the daily limits, the weekly report. It is the family's local zone, set once with
 * APP_TIMEZONE (an IANA name such as America/Santiago). Without it PHP's default applies, which is
 * UTC in the container image.
 */
final class AppTimezone
{
    public const VARIABLE = 'APP_TIMEZONE';

    /** The unmet requirement as a sentence, or null when the setting is valid or not set. */
    public static function problem(EnvironmentConfig $env): ?string
    {
        $name = trim((string) $env->getString(self::VARIABLE, ''));
        if ($name === '' || self::valid($name)) {
            return null;
        }
        return self::VARIABLE . ' is "' . htmlspecialchars($name) . '", which is not a time zone name '
            . '(use a name such as America/Santiago or Europe/Madrid).';
    }

    /** Makes the configured zone the default one; returns its name, or null when none is set. */
    public static function apply(EnvironmentConfig $env): ?string
    {
        $name = trim((string) $env->getString(self::VARIABLE, ''));
        if ($name === '') {
            return null;
        }
        if (!self::valid($name)) {
            throw new RuntimeException(self::VARIABLE . ' is not a time zone name: ' . $name);
        }
        date_default_timezone_set($name);
        return $name;
    }

    private static function valid(string $name): bool
    {
        try {
            new DateTimeZone($name);
            return true;
        } catch (\Exception) {
            return false;
        }
    }
}
