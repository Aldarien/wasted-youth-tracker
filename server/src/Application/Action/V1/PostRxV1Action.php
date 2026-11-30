<?php

namespace Zieren\WYT\Application\Action\V1;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Action\PostRxAction;

/**
 * Stub for POST /v1/rx: delegates to the legacy action (RxService) and returns its text body
 * unchanged, marked with X-WYT-Stub. Replaced by the JSON implementation in P2-2.1.
 */
class PostRxV1Action
{
    public function __construct(private readonly PostRxAction $legacy)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return ($this->legacy)($request, $response)->withHeader('X-WYT-Stub', 'legacy-text');
    }
}
