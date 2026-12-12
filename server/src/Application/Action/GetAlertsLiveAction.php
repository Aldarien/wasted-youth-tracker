<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Alert\AlertCaps;
use Zieren\WYT\Application\Api\ParentApi;

/**
 * GET /alerts/live: what the open alerts look like now, for the pages that update themselves
 * (toasts.js): the banner, the list of /alerts and the number shown in the header.
 */
final class GetAlertsLiveAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentApi $api
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = json_encode([
            'count' => count($this->api->openAlerts(AlertCaps::BANNER)),
            'banner' => $this->view->fetch('alerts-toasts.twig'),
            'list' => $this->view->fetch('alerts-list.twig', ['alerts' => $this->api->openAlerts()]),
        ], JSON_THROW_ON_ERROR);
        $response->getBody()->write($body);
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
