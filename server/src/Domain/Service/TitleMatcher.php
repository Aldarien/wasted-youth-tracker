<?php

namespace Zieren\WYT\Domain\Service;

use InvalidArgumentException;

/**
 * Window-title patterns are regular expressions of PHP (PCRE), without regard to case, accented
 * letters included. This is the only place that checks and matches them; the database just keeps them.
 */
final class TitleMatcher
{
    /** A delimiter nobody types, so that every printable character in a pattern means what it says. */
    private const DELIMITER = "\x01";

    /** Why the pattern is not valid, or null when it is. */
    public static function error(string $pattern): ?string
    {
        if (str_contains($pattern, self::DELIMITER)) {
            return 'it contains a control character';
        }
        $reason = null;
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = (string) preg_replace('/^preg_match\(\): (Compilation failed: )?/', '', $message);
            return true;
        });
        try {
            $valid = preg_match(self::compiled($pattern), '') !== false;
        } finally {
            restore_error_handler();
        }
        return $valid ? null : ($reason ?? preg_last_error_msg());
    }

    public static function assertValid(string $pattern): void
    {
        $reason = self::error($pattern);
        if ($reason !== null) {
            throw new InvalidArgumentException("That pattern is not valid: $pattern ($reason)");
        }
    }

    /** An invalid pattern (saved when the database did the matching) catches nothing. */
    public static function matches(string $pattern, string $title): bool
    {
        // Titles stored by older versions can end in half a letter.
        return self::error($pattern) === null
            && preg_match(self::compiled($pattern), mb_scrub($title, 'UTF-8')) === 1;
    }

    private static function compiled(string $pattern): string
    {
        return self::DELIMITER . $pattern . self::DELIMITER . 'iu';
    }
}
