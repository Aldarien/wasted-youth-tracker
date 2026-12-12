<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;

/** GET /report: the weekly report as a page (the same body is emailed by bin/send-weekly-report.php). */
final class GetReportAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly ParentApi $api
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'report.twig', ['report' => $this->forTheBody($this->api->report())]);
    }

    /**
     * report-body.twig is shared with the weekly email, which reads the WeeklyReport objects (camelCase names).
     * The page keeps that partial untouched and gives it the API's numbers under those names.
     *
     * @param array<string, mixed> $report the answer of ParentApi::report()
     * @return array<string, mixed>
     */
    private function forTheBody(array $report): array
    {
        return [
            'from' => $report['from'],
            'to' => $report['to'],
            'children' => array_map(static fn (array $child): array => [
                'userId' => $child['id'],
                'activeSeconds' => $child['active_seconds'],
                'byClass' => $child['by_class'],
                'topSites' => $child['top_sites'],
            ], $report['children']),
        ];
    }
}
