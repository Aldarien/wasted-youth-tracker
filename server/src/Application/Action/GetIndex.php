<?php
namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\ViewModel\ConsoleActivitiesPresenter;
use Zieren\WYT\Application\ViewModel\ConsoleBlocksPresenter;
use Zieren\WYT\Application\ViewModel\ConsoleFeedPresenter;
use Zieren\WYT\Application\ViewModel\ConsoleOverviewPresenter;
use Zieren\WYT\Domain\Clock;

class GetIndex
{
    public function __construct(
        private readonly Twig $view,
        private readonly AdminViewService $adminViewService,
        private readonly Clock $clock,
        private readonly ParentApi $api,
        private readonly ConsoleBlocksPresenter $presenter = new ConsoleBlocksPresenter(),
        private readonly ConsoleFeedPresenter $feedPresenter = new ConsoleFeedPresenter(),
        private readonly ConsoleActivitiesPresenter $activitiesPresenter = new ConsoleActivitiesPresenter(),
        private readonly ConsoleOverviewPresenter $overviewPresenter = new ConsoleOverviewPresenter()
    ) {
    }

    /**
     * The console page. The children, classes, patterns and limits the forms are built from come from AdminViewService;
     * the devices, parent activity, settings, activity feed, activities and overview (cards, attention, setup) come
     * through the parent API, as an MCP client would read them.
     */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $pageData = $this->adminViewService->getPageData();
        $zone = $this->clock->now()->getTimezone();
        $overview = $this->api->overview();
        $dashboard = $this->feedPresenter->feed($this->api->activity(), $zone)
            + ['children' => $this->overviewPresenter->children($overview, $zone)];

        return $this->view->render($response, 'index.twig', array_merge(
            $pageData->toArray(),
            $this->presenter->settings($this->api->settings(), $zone),
            $this->activitiesPresenter->activities($this->api->activities(), $pageData->users),
            $this->presenter->devices($this->api->devices()),
            [
                'attention' => $this->overviewPresenter->attention($overview['attention']),
                'wizard' => $this->overviewPresenter->wizard($this->api->setup()),
                'dashboard' => $dashboard,
                'pruneFromDate' => $this->clock->now(),
                'auditEntries' => $this->presenter->audit($this->api->audit()),
            ]
        ));
    }
}
