<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /patterns/check?regex=…: 204 when the pattern can be saved, else 400 with the reason. */
final class GetPatternCheckAction
{
    public function __construct(private readonly ParentApi $api)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $regex = $request->getQueryParams()['regex'] ?? null;
        $regex = is_string($regex) ? $regex : '';
        // The API says "cannot be empty" for a field still empty; the page says nothing while the parent types.
        $reason = trim($regex) === '' ? null : $this->api->patternCheck($regex);
        if ($reason === null) {
            return $response->withStatus(204);
        }
        $response->getBody()->write($reason);
        return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
