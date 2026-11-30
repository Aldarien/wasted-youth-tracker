<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Action\GetConfigAction;

/**
 * Stub for GET /v1/config: delegates to the legacy action (ClientConfigService) and returns
 * its text body unchanged, marked with X-WYT-Stub. Replaced by the JSON implementation in P2-3.1.
 */
class GetConfigV1Action
{
    public function __construct(private readonly GetConfigAction $legacy)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return ($this->legacy)($request, $response)->withHeader('X-WYT-Stub', 'legacy-text');
    }
}
