<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Query\ActivityTrendService;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/** P4-3.2 / P4-3.3: trend chart and side-by-side comparison, rendered as plain SVG. */
final class GetChartsAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly UserRepositoryInterface $users,
        private readonly ActivityTrendService $trends
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $days = $this->trends->clampDays((int) ($request->getQueryParams()['days'] ?? ActivityTrendService::DEFAULT_DAYS));
        $users = $this->users->findAll();
        return $this->view->render($response, 'charts.twig', [
            'chart' => $this->trends->getChart($users, $days),
            'days' => $days,
            'ranges' => [7, 14, 30, 90],
            'children' => array_map(static fn ($u): string => $u->id, $users),
        ]);
    }
}
