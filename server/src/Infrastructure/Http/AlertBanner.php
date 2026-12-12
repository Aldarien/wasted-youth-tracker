<?php

namespace Zieren\WYT\Infrastructure\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Zieren\WYT\Application\Alert\AlertCaps;
use Zieren\WYT\Application\Api\ParentApi;

/**
 * Twig global `alertBanner`: {{ alertBanner.alerts }} is queried lazily, only on pages that show the banner,
 * and once per request (the header and the toasts both ask). As a middleware of the admin routes it forgets
 * the last answer when a request starts, because the object lives as long as the process may serve requests.
 */
final class AlertBanner implements MiddlewareInterface
{
    /** @var list<array{id: ?int, type: string, message: string, created_at: int}>|null */
    private ?array $alerts = null;

    /** @param \Closure(): ParentApi $api builds the API when the banner first needs it, not when Twig is created */
    public function __construct(private readonly \Closure $api)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->alerts = null;
        return $handler->handle($request);
    }

    /** @return list<array{id: ?int, type: string, message: string, created_at: int}> */
    public function alerts(): array
    {
        if ($this->alerts !== null) {
            return $this->alerts;
        }
        try {
            return $this->alerts = ($this->api)()->openAlerts(AlertCaps::BANNER);
        } catch (\Throwable) {
            return $this->alerts = []; // a banner must never take the page down (e.g. before the migration ran)
        }
    }
}
