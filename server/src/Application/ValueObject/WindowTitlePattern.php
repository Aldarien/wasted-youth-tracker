<?php

namespace Zieren\WYT\Application\ValueObject;

use InvalidArgumentException;
use Zieren\WYT\Domain\Service\TitleMatcher;

final class WindowTitlePattern
{
    public const EMPTY_REASON = 'Title pattern cannot be empty.';

    public readonly string $value;

    public function __construct(string $value)
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException(self::EMPTY_REASON);
        }
        TitleMatcher::assertValid($trimmed);
        $this->value = $trimmed;
    }

    /** The pattern for "title contains / starts with / ends with / is exactly" one of some words. */
    public static function fromWords(string $mode, string $words, bool $wholeWord): self
    {
        $alternatives = [];
        foreach (explode(',', $words) as $word) {
            if (trim($word) !== '') {
                $alternatives[] = preg_quote(trim($word)); // symbols mean themselves
            }
        }
        if (!$alternatives) {
            throw new InvalidArgumentException('Type at least one word.');
        }
        $body = count($alternatives) === 1 ? $alternatives[0] : '(' . implode('|', $alternatives) . ')';
        // Not \b, which finds no edge beside a word that ends in a symbol, such as "c++".
        $before = $wholeWord ? '(?<!\w)' : '';
        $after = $wholeWord ? '(?!\w)' : '';
        return new self(match ($mode) {
            'contains' => $before . $body . $after,
            'starts' => '^' . $body . $after,
            'ends' => $before . $body . '$',
            'exact' => '^' . $body . '$',
            default => throw new InvalidArgumentException('Unknown kind of pattern.'),
        });
    }}
