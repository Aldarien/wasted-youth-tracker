<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Clock;

/** GET /tokens: every parent's access tokens and the form for a new one. */
final class GetTokensAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentTokenService $tokens,
        private readonly Clock $clock
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'tokens.twig', [
            'tokens' => $this->tokens->all(),
            'now' => $this->clock->now()->getTimestamp(),
            'lifetimes' => ParentTokenService::DAYS,
            'defaultDays' => ParentTokenService::DEFAULT_DAYS,
            'maxNameLength' => ParentTokenService::MAX_NAME_BYTES,
        ]);
    }
}
