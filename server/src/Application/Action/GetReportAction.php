<?php

namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Report\WeeklyReportQuery;

/** GET /report: the weekly report as a page (the same body is emailed by bin/send-weekly-report.php). */
final class GetReportAction
{
    public function __construct(
        private readonly Twig $view,
        private readonly WeeklyReportQuery $query
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'report.twig', ['report' => $this->query->build()]);
    }
}
