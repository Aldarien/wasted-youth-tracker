<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Query\RuleSuggestionService;
use Zieren\WYT\Application\ViewModel\RuleSuggestion;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** GET /suggestions: the rules proposed from unclassified window titles. */
class SuggestionsReader
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly RuleSuggestionService $suggestions
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        return [
            'window_days' => RuleSuggestionService::WINDOW_DAYS,
            'suggestions' => array_map(static fn (RuleSuggestion $suggestion): array => [
                'name' => $suggestion->name,
                'pattern' => $suggestion->pattern,
                'seconds' => $suggestion->seconds,
                'title_count' => $suggestion->titleCount,
                'examples' => $suggestion->examples,
            ], $this->suggestions->suggest($this->users->findAll())),
        ];
    }
}
