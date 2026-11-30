<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;
use Zieren\WYT\Domain\Repository\ParentRepositoryInterface;

final class GetLoginAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentSessionInterface $session,
        private readonly ParentRepositoryInterface $parents
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->session->start($request);
        if ($this->session->parentId() !== null) {
            return $response->withHeader('Location', '/')->withStatus(303);
        }
        if ($this->parents->count() === 0) {
            return $response->withHeader('Location', '/setup')->withStatus(303);
        }
        return $this->view->render($response, 'login.twig', ['error' => false, 'username' => ''])
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
