<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;

final class PostLogoutAction
{
    public function __construct(private readonly ParentSessionInterface $session)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->session->start($request);
        $this->session->logout();
        return $response->withHeader('Location', '/login')->withStatus(303);
    }
}
