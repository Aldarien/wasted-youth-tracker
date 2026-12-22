<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;

/** P4-5: suggested rules from unclassified titles; each has a one-click form posting to "/". */
final class GetSuggestionsAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentApi $api
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $suggestions = $this->api->suggestions();

        return $this->view->render($response, 'suggestions.twig', [
            'suggestions' => $suggestions['suggestions'],
            'windowDays' => $suggestions['window_days'],
        ]);
    }
}
