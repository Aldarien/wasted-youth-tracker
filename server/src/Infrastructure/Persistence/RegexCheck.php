<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use InvalidArgumentException;
use PDOException;

/** Patterns are matched by the database, so it is the one to say whether a pattern is valid. */
final class RegexCheck
{
    public static function assertValid(Connection $connection, string $regex): void
    {
        try {
            $connection->query("SELECT 'test' REGEXP %s", $regex);
        } catch (PDOException $e) {
            throw new InvalidArgumentException('That pattern is not valid: ' . $regex, 0, $e);
        }
    }
}
