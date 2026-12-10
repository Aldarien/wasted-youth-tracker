<?php

namespace Zieren\WYT\Application\ValueObject;

use InvalidArgumentException;

final class WindowTitlePattern
{
    public readonly string $value;

    public function __construct(string $value)
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Title pattern cannot be empty.');
        }
        $this->value = $trimmed;
    }

    /**
     * What separates two words: ASCII spaces and punctuation, as a negated set. Titles reach the
     * database as UTF-8 bytes in latin1 columns, so \b would break words apart at accented letters.
     */
    private const IN_WORD = '[^ -/:-@\\[-`{-~]';

    /** The pattern for "title contains / starts with / ends with / is exactly" one of some words. */
    public static function fromWords(string $mode, string $words, bool $wholeWord): self
    {
        $alternatives = [];
        foreach (explode(',', $words) as $word) {
            if (trim($word) !== '') {
                $alternatives[] = self::literal(trim($word));
            }
        }
        if (!$alternatives) {
            throw new InvalidArgumentException('Type at least one word.');
        }
        $body = count($alternatives) === 1 ? $alternatives[0] : '(' . implode('|', $alternatives) . ')';
        $before = $wholeWord ? '(?<!' . self::IN_WORD . ')' : '';
        $after = $wholeWord ? '(?!' . self::IN_WORD . ')' : '';
        return new self(match ($mode) {
            'contains' => $before . $body . $after,
            'starts' => '^' . $body . $after,
            'ends' => $before . $body . '$',
            'exact' => '^' . $body . '$',
            default => throw new InvalidArgumentException('Unknown kind of pattern.'),
        });
    }

    /** The word as a pattern: symbols mean themselves, accented letters match in either case. */
    private static function literal(string $word): string
    {
        $escaped = (string) preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $word);
        // The database ignores case for plain letters only.
        return (string) preg_replace_callback('/[^\x00-\x7F]/u', static function (array $match): string {
            $lower = mb_strtolower($match[0], 'UTF-8');
            $upper = mb_strtoupper($match[0], 'UTF-8');
            return $lower === $upper ? $match[0] : "($lower|$upper)";
        }, $escaped);
    }
}
