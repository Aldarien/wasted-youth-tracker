<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\ViewModel\TrendChartPresenter;

/** P4-3.2 / P4-3.3: trend chart and side-by-side comparison, rendered as plain SVG. */
final class GetChartsAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentApi $api,
        private readonly TrendChartPresenter $presenter
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // The query value is cast with (int), so garbage becomes 0 (the API would read it as absent); the API then clamps it to 1..90.
        $days = $request->getQueryParams()['days'] ?? null;
        $trends = $this->api->trends($days === null ? null : (int) $days);

        return $this->view->render($response, 'charts.twig', [
            'chart' => $this->presenter->present($trends),
            'days' => $trends['days'],
            'ranges' => [7, 14, 30, 90],
            'children' => array_column($trends['children'], 'id'),
        ]);
    }
}
