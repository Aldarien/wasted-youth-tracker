<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Query\RuleSuggestionService;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** P4-5: suggested rules from unclassified titles; each has a one-click form posting to "/". */
final class GetSuggestionsAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly UserRepositoryInterface $users,
        private readonly RuleSuggestionService $suggestions
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'suggestions.twig', [
            'suggestions' => $this->suggestions->suggest($this->users->findAll()),
            'windowDays' => RuleSuggestionService::WINDOW_DAYS,
        ]);
    }
}
