<?php

namespace Zieren\WYT\Infrastructure\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Application\Service\Contract\ParentSessionInterface;

/** Sends requests without a signed-in parent to /login; the parent id is exposed as a request attribute. */
final class RequireParentSession implements MiddlewareInterface
{
    public const PARENT_ID_ATTRIBUTE = 'parentId';

    public function __construct(private readonly ParentSessionInterface $session)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start($request);
        $parentId = $this->session->parentId();
        if ($parentId === null) {
            return new Response(303, ['Location' => '/login', 'Cache-Control' => 'no-store']);
        }
        return $handler->handle($request->withAttribute(self::PARENT_ID_ATTRIBUTE, $parentId));
    }
}
