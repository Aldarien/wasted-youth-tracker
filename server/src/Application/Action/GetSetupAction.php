<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Domain\Repository\ParentRepositoryInterface;

final class GetSetupAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentRepositoryInterface $parents
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->parents->count() > 0) {
            return $response->withStatus(404);
        }
        return $this->view->render($response, 'setup.twig', ['error' => null, 'username' => ''])
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
