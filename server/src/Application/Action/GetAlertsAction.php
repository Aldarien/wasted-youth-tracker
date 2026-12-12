<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /alerts: open alerts and the rules that raise them. */
final class GetAlertsAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentApi $api
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $data = $this->api->alerts();
        return $this->view->render($response, 'alerts.twig', [
            'alerts' => $data['alerts'],
            'rules' => $data['rules'],
            'emailConfigured' => $data['email_configured'],
        ]);
    }
}
