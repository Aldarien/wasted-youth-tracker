<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Zieren\WYT\Application\Action\GetIndex;
use Zieren\WYT\Application\Action\PostIndex;
use Zieren\WYT\Application\Command\AddClassCommand;
use Zieren\WYT\Application\Command\AddUserCommand;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Service\AdminViewService;
use Zieren\WYT\Application\ViewModel\AdminPageView;
use Zieren\WYT\Application\ViewModel\BudgetStatusView;
use Zieren\WYT\Application\ViewModel\ChildStatusView;
use Zieren\WYT\Application\ViewModel\DashboardView;
use Zieren\WYT\Application\ViewModel\SetupProgressView;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Entity\ActivityClass;
use Zieren\WYT\Domain\Entity\Classification;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;

class AdminViewTest extends TestCase
{
    public function testIndexRendersTwigView(): void
    {
        $adminView = $this->createStub(AdminViewService::class);
        $adminView->method('getPageData')->willReturn(new AdminPageView(
            [new User('u1')],
            [new ActivityClass(2, 'Work')],
            [2 => [new Classification(2, 2, 10, '/mail/i')]],
            [],
            [],
            ['u1' => [3 => ['name' => 'Browsing', 'is_total' => false]]],
            new DashboardView(
                new SetupProgressView(true, false, false, false),
                1,
                1,
                0,
                [],
                [],
                [
                    'u1' => new ChildStatusView(null, false, null, null, null, '', [
                        new BudgetStatusView('Browsing', 300, false),
                        new BudgetStatusView('Games', 0, false, '17:00'),
                    ]),
                ],
                []
            )
        ));
        $twig = Twig::create(dirname(__DIR__, 2) . '/resources/views');
        $twig->addExtension(new \Zieren\WYT\Infrastructure\I18n\TwigPreferencesExtension(
            new \Zieren\WYT\Infrastructure\I18n\Preferences()
        ));
        $twig->addExtension(new \Zieren\WYT\Infrastructure\Http\CsrfTwigExtension(
            new \Zieren\WYT\Application\Service\CsrfTokenService(new \Zieren\WYT\Tests\Support\ArrayParentSession())
        ));
        $action = new GetIndex(
            $twig,
            $adminView,
            new FrozenClock(new DateTimeImmutable('@1000')),
            $this->consolePage()
        );

        $response = $action(new ServerRequest('GET', '/'), new Response());

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Wasted Youth Tracker - Admin', $body);
        $this->assertStringContainsString('u1', $body);
        $this->assertStringContainsString('Work', $body);
        $this->assertStringContainsString('Browsing', $body);
        $this->assertStringContainsString('opens at 17:00', $body);
        $this->assertStringContainsString('warn_seconds', $body);
        $this->assertStringContainsString('spotify.exe = Spotify', $body);
    }

    public function testAddUserPostDispatchesCommandAndRedirects(): void
    {
        $bus = new class() extends CommandBus {
            public array $commands = [];
            public function dispatch(Command $command): void
            {
                $this->commands[] = $command;
            }
        };
        $action = new PostIndex($this->apiOver($bus));

        $request = (new ServerRequest('POST', '/'))
            ->withParsedBody(['addUser' => 'Add', 'userId' => 'u1']);
        $response = $action($request, new Response());

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
        $this->assertCount(1, $bus->commands);
        $this->assertInstanceOf(AddUserCommand::class, $bus->commands[0]);
        $this->assertSame('u1', $bus->commands[0]->userId);
    }

    public function testInvalidPruneDateReturnsBadRequest(): void
    {
        $bus = new CommandBus();
        $action = new PostIndex($this->apiOver($bus));

        $request = (new ServerRequest('POST', '/'))
            ->withParsedBody(['prune' => 'DELETE', 'datePrune' => 'invalid']);

        $this->assertSame(400, $action($request, new Response())->getStatusCode());
    }

    public function testAddClassPostDispatchesCommandAndRedirects(): void
    {
        $bus = new class() extends CommandBus {
            public array $commands = [];
            public function dispatch(Command $command): void
            {
                $this->commands[] = $command;
            }
        };
        $action = new PostIndex($this->apiOver($bus));

        $request = (new ServerRequest('POST', '/'))
            ->withParsedBody(['addClass' => 'Add', 'className' => 'School']);
        $response = $action($request, new Response());

        $this->assertSame(303, $response->getStatusCode());
        $this->assertCount(1, $bus->commands);
        $this->assertInstanceOf(AddClassCommand::class, $bus->commands[0]);
        $this->assertSame('School', $bus->commands[0]->name->value);
    }

    public function testInvalidReclassifyDateReturnsBadRequest(): void
    {
        $bus = new CommandBus();
        $action = new PostIndex($this->apiOver($bus));

        $request = (new ServerRequest('POST', '/'))
            ->withParsedBody(['reclassify' => 'Reclassify', 'reclassifyFrom' => 'invalid']);

        $this->assertSame(400, $action($request, new Response())->getStatusCode());
    }

    /** A parent API whose writes are the catalogue's commands handed to this bus (the readers are not needed here). */
    private function apiOver(CommandBus $bus): ParentApi
    {
        $catalogue = new ActionCatalogue();
        $api = $this->createStub(ParentApi::class);
        $api->method('perform')->willReturnCallback(
            static function (Caller $caller, string $action, array $input) use ($catalogue, $bus): void {
                $bus->dispatch($catalogue->build($action, $input));
            }
        );
        return $api;
    }

    /**
     * The parent API as the console reads it: one child u1 with two limits, no feed, no devices, the client settings
     * the page prints.
     */
    private function consolePage(): ParentApi
    {
        $limit = static fn (int $id, string $name, int $seconds, ?string $opensAt): array => [
            'limit_id' => $id, 'name' => $name, 'remaining_seconds' => $seconds, 'locked' => false, 'opens_at' => $opensAt,
        ];
        $api = $this->createStub(ParentApi::class);
        $api->method('overview')->willReturn([
            'date' => '1970-01-01',
            'time_zone' => 'UTC',
            'children' => [[
                'id' => 'u1', 'last_seen_at' => null, 'live' => false, 'now' => null, 'client_error' => '',
                'limits' => [$limit(3, 'Browsing', 300, null), $limit(4, 'Games', 0, '17:00')],
            ]],
            'attention' => [],
        ]);
        $api->method('setup')->willReturn(['first_child' => ['id' => 'u1', 'total_limit_id' => null, 'daily_minutes' => null]]);
        $api->method('activity')->willReturn(['recent' => [], 'unclassified' => [], 'sites' => []]);
        $api->method('activities')->willReturn(['activities' => []]);
        $api->method('devices')->willReturn(['devices' => [], 'unassigned_accounts' => [], 'client_package' => null]);
        $api->method('audit')->willReturn(['entries' => []]);
        $api->method('settings')->willReturn([
            'global' => [],
            'access' => [
                'lists' => [], 'only_allowed_sites' => false, 'only_allowed_apps' => false, 'time_up' => '', 'on_return' => '',
            ],
            'unassigned_daily_minutes' => 30,
            'retention' => ['days' => null, 'next_cutoff' => null, 'last_run_at' => null, 'last_cutoff' => null],
            'client' => [
                'settings' => [['key' => 'warn_seconds', 'value' => 300]],
                'ignore_processes' => ['explorer.exe'],
                'watch_processes' => [['process' => 'spotify.exe', 'title' => 'Spotify']],
            ],
        ]);
        return $api;
    }
}
