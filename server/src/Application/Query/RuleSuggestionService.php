<?php

namespace Zieren\WYT\Application\Query;

use Zieren\WYT\Application\ViewModel\RuleSuggestion;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ActivityQueryRepositoryInterface;

/**
 * P4-5.1: proposes a window-title regex from the most common unclassified titles.
 *
 * Unclassified titles are grouped by the part that most likely names the app: the last segment of
 * "Document - App" style titles, otherwise the first word. Groups are ranked by total time.
 */
class RuleSuggestionService
{
    public const WINDOW_DAYS = 14;
    public const MAX_SUGGESTIONS = 8;
    public const MIN_KEY_LENGTH = 3;
    private const TITLES_PER_USER = 200;
    private const EXAMPLES = 3;
    private const SEPARATOR = '/\s+[-\x{2013}\x{2014}|\x{00B7}]\s+/u';

    public function __construct(
        private readonly Clock $clock,
        private readonly ActivityQueryRepositoryInterface $activity
    ) {
    }

    /**
     * @param User[] $users
     * @return list<RuleSuggestion>
     */
    public function suggest(array $users): array
    {
        $to = $this->clock->now();
        $from = $to->modify('-' . self::WINDOW_DAYS . ' days');

        /** @var array<string, array{name: string, seconds: int, titles: array<string, int>}> $groups */
        $groups = [];
        foreach ($users as $user) {
            foreach ($this->activity->queryTopUnclassified($user->id, $from, $to, true, self::TITLES_PER_USER) as [$seconds, $title]) {
                $key = self::keyFor($title);
                if ($key === null) {
                    continue;
                }
                $id = mb_strtolower($key);
                $groups[$id] ??= ['name' => $key, 'seconds' => 0, 'titles' => []];
                $groups[$id]['seconds'] += $seconds;
                $groups[$id]['titles'][$title] = ($groups[$id]['titles'][$title] ?? 0) + $seconds;
            }
        }

        uasort($groups, static fn (array $a, array $b): int => $b['seconds'] <=> $a['seconds'] ?: strcmp($a['name'], $b['name']));

        $result = [];
        foreach (array_slice($groups, 0, self::MAX_SUGGESTIONS) as $group) {
            arsort($group['titles']);
            $result[] = new RuleSuggestion(
                $group['name'],
                self::patternFor($group['name']),
                $group['seconds'],
                count($group['titles']),
                array_slice(array_map('strval', array_keys($group['titles'])), 0, self::EXAMPLES)
            );
        }
        return $result;
    }

    /** The regex a suggestion creates: any title containing the key, same style as "Block". */
    public static function patternFor(string $key): string
    {
        return '.*' . preg_quote($key, '/') . '.*';
    }

    public static function keyFor(string $title): ?string
    {
        $segments = preg_split(self::SEPARATOR, trim($title));
        if ($segments === false) {
            return null; // not valid UTF-8
        }
        if (count($segments) > 1) {
            $candidate = trim((string) end($segments));
        } else {
            $words = preg_split('/[^\p{L}\p{N}]+/u', $segments[0], -1, PREG_SPLIT_NO_EMPTY);
            $candidate = '';
            foreach ($words === false ? [] : $words as $word) {
                if (!ctype_digit($word)) {
                    $candidate = $word;
                    break;
                }
            }
        }
        return mb_strlen($candidate) >= self::MIN_KEY_LENGTH ? mb_substr($candidate, 0, 60) : null;
    }
}
