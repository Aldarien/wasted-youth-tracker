<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/** GET /alerts: open alerts and the rules that raise them. */
final class GetAlertsAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly AlertRepositoryInterface $alerts,
        private readonly AlertEvaluator $evaluator,
        private readonly bool $emailConfigured
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'alerts.twig', [
            'alerts' => $this->alerts->unacknowledged(200),
            'rules' => $this->evaluator->rules(),
            'emailConfigured' => $this->emailConfigured,
        ]);
    }
}
