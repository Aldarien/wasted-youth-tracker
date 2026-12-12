<?php
namespace Zieren\WYT\Application\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\Service\ClientConfigService;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Application\ViewModel\AdminPageView;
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
        private readonly ?RetentionServiceInterface $retention = null,
        private readonly ?ClientConfigService $clientConfigService = null,
        private readonly ?ParentApi $api = null,
        private readonly ConsoleBlocksPresenter $presenter = new ConsoleBlocksPresenter(),
        private readonly ConsoleFeedPresenter $feedPresenter = new ConsoleFeedPresenter(),
        private readonly ConsoleActivitiesPresenter $activitiesPresenter = new ConsoleActivitiesPresenter(),
        private readonly ConsoleOverviewPresenter $overviewPresenter = new ConsoleOverviewPresenter()
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($response, 'index.twig', $this->variables());
    }

    /**
     * Everything the console page shows.
     *
     * @return array<string, mixed>
     */
    public function variables(): array
    {
        $pageData = $this->adminViewService->getPageData();
        // The devices, the parent activity, the settings, the activity feed and the overview (cards, attention, setup) come
        // through the parent API, as an MCP client would read them.
        $overview = $this->overview($pageData);
        $dashboard = $this->api === null
            ? $pageData->dashboard
            : $pageData->dashboard
                ->withFeed($this->feedPresenter->feed($this->api->activity(), $this->clock->now()->getTimezone()))
                ->withChildren($overview['children']);
        $devices = $this->api === null
            ? ['devices' => [], 'unassignedAccounts' => [], 'clientPackage' => null]
            : $this->presenter->devices($this->api->devices());
        return array_merge(
            $pageData->toArray(),
            $this->settings($pageData->users),
            $this->activities($pageData),
            [
                'attention' => $overview['attention'],
                'wizard' => $overview['wizard'],
                'dashboard' => $dashboard,
                'pruneFromDate' => $this->clock->now(),
                'auditEntries' => $this->api === null ? [] : $this->presenter->audit($this->api->audit()),
            ],
            $devices
        );
    }

    /**
     * The cards of Right now, the rows of Needs attention and the Get started wizard.
     *
     * @return array{children: array<string, \Zieren\WYT\Application\ViewModel\ChildStatusView>, attention: list<array<string, mixed>>, wizard: array<string, mixed>}
     */
    private function overview(AdminPageView $pageData): array
    {
        if ($this->api !== null) {
            $answer = $this->api->overview();
            return [
                'children' => $this->overviewPresenter->children($answer, $this->clock->now()->getTimezone()),
                'attention' => $this->overviewPresenter->attention($answer['attention']),
                'wizard' => $this->overviewPresenter->wizard($this->api->setup()),
            ];
        }
        // Without the API (what AdminViewTest builds): the view and the limits of AdminViewService, through the same rules.
        return ['children' => $pageData->dashboard->children]
            + $this->overviewPresenter->fromRows($pageData->users, $pageData->dashboard, $pageData->limits);
    }

    /**
     * The switches of the Activities tab and the daily minutes of each activity's own limit.
     *
     * @return array<string, mixed>
     */
    private function activities(AdminPageView $pageData): array
    {
        if ($this->api !== null) {
            return $this->activitiesPresenter->activities($this->api->activities(), $pageData->users);
        }
        // Without the API (what AdminViewTest builds): the rows of AdminViewService, through the same ActivityLimit rule.
        $names = [];
        foreach ($pageData->classes as $class) {
            $names[$class->id] = $class->name;
        }
        return $this->activitiesPresenter->fromRows($names, $pageData->users, $pageData->limits, $pageData->mappings);
    }

    /**
     * The settings tab, retention, client settings and the daily minutes of unassigned accounts.
     *
     * @param \Zieren\WYT\Domain\Entity\User[] $users
     * @return array<string, mixed>
     */
    private function settings(array $users): array
    {
        if ($this->api !== null) {
            return $this->presenter->settings($this->api->settings(), $this->clock->now()->getTimezone());
        }
        // Without the API (what AdminViewTest builds): the services, as before. Goes with their constructor positions.
        return [
            'accessScopes' => $this->accessScopes($users),
            'retention' => $this->retention?->getStatus(),
            'clientSettings' => $this->clientConfigService?->getClientSettings(),
            'unassignedDailyMinutes' => $this->clientConfigService === null
                ? null
                : intdiv($this->clientConfigService->getUnassignedDailySeconds(), 60),
        ];
    }

    /**
     * Block and allow lists for the "Block & allow" tab: one block for everyone, one per child.
     *
     * @param \Zieren\WYT\Domain\Entity\User[] $users
     * @return list<array<string, mixed>>
     */
    private function accessScopes(array $users): array
    {
        if ($this->clientConfigService === null) {
            return [];
        }
        $scopes = [['id' => '', 'label' => 'Everyone'] + $this->clientConfigService->accessScope(null)];
        foreach ($users as $user) {
            $scopes[] = ['id' => $user->id, 'label' => $user->id] + $this->clientConfigService->accessScope($user->id);
        }
        return $scopes;
    }
}
