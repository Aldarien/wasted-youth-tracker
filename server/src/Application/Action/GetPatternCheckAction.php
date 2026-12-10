<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Domain\Service\TitleMatcher;

/** GET /patterns/check?regex=…: 204 when the pattern can be saved, else 400 with the reason. */
final class GetPatternCheckAction
{
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $regex = $request->getQueryParams()['regex'] ?? null;
        // Saving trims the pattern, so the check does too.
        $reason = TitleMatcher::error(trim(is_string($regex) ? $regex : ''));
        if ($reason === null) {
            return $response->withStatus(204);
        }
        $response->getBody()->write($reason);
        return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
