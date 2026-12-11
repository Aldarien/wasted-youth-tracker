<?php

namespace Zieren\WYT\Application\Query;

use InvalidArgumentException;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\WindowTitleSearchRepositoryInterface;
use Zieren\WYT\Domain\Service\TitleMatcher;

/** What a window-title pattern is good for, as the console and the parent API tell it. */
class PatternPreviewQuery
{
    private const DAYS = 30;
    private const LISTED = 20;

    public function __construct(
        private readonly Clock $clock,
        private readonly WindowTitleSearchRepositoryInterface $titles
    ) {
    }

    /**
     * Which recent window titles a pattern catches.
     *
     * @param array<array-key, mixed> $query either the builder's choices (mode, words, whole) or a
     *     typed pattern (regex); a value that is not a string counts as absent
     * @return array{pattern: string, days: int, total: int, matched: int, titles: list<string>}
     * @throws InvalidArgumentException when the pattern cannot be used
     */
    public function preview(array $query): array
    {
        $text = array_filter($query, 'is_string');
        $pattern = isset($text['mode'])
            ? WindowTitlePattern::fromWords($text['mode'], $text['words'] ?? '', isset($text['whole']))
            : new WindowTitlePattern($text['regex'] ?? '');

        $seen = $this->titles->titlesSince($this->clock->now()->modify('-' . self::DAYS . ' days'));
        $caught = array_values(array_filter(
            $seen,
            static fn (string $title): bool => TitleMatcher::matches($pattern->value, $title)
        ));

        return [
            'pattern' => $pattern->value,
            'days' => self::DAYS,
            'total' => count($seen),
            'matched' => count($caught),
            'titles' => array_slice($caught, 0, self::LISTED),
        ];
    }

    /** Why the typed pattern cannot be used, or null when it can. */
    public function check(string $regex): ?string
    {
        // Saving trims the pattern, so the check does too.
        return TitleMatcher::error(trim($regex));
    }
}
