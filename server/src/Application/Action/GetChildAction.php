<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\ViewModel\ChildPagePresenter;

/**
 * GET /children/{id}: everything about one child on one page (status, time limits, block and
 * allow lists, what happens at the end of the time, Windows accounts, settings).
 */
final class GetChildAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentApi $api,
        private readonly ChildPagePresenter $presenter
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, string $id): ResponseInterface
    {
        $child = $this->api->child($id, (int) ($request->getQueryParams()['history'] ?? 1));
        if ($child === null) {
            $response->getBody()->write('No such child.');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        return $this->view->render($response, 'child.twig', $this->presenter->present($child));
    }
}
