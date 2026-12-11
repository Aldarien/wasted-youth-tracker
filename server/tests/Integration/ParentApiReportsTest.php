<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertRules;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

final class ParentApiReportsTest extends ParentApiTestCase
{
    private App $app;
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->buildApp();
        $this->secret = $this->token($this->app);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        return $container->get($id);
    }

    private function override(string $id, mixed $value): void
    {
        $container = $this->app->getContainer();
        $this->assertInstanceOf(\DI\Container::class, $container);
        $container->set($id, $value);
    }

    /** Fixes the app's time at today's noon, so "today" cannot change under a test. */
    private function freezeAtNoon(): DateTimeImmutable
    {
        $noon = new DateTimeImmutable('today 12:00');
        $this->override(Clock::class, new FrozenClock($noon));
        return $noon;
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        return $this->json($this->apiGet($this->app, $path, $this->secret));
    }

    /** 720 s in a game, then (earlier) 200 s on a web site, both today and unclassified. */
    private function seedActivity(string $child, int $now): void
    {
        $this->service(UserManagementServiceInterface::class)->addUser($child);
        $activity = new PdoActivityRepository($this->connection);
        $activity->save(new ActivityRecord(
            $child,
            $now - 780,
            $now - 780,
            $now - 60,
            1,
            'Level 1 - Blockcraft'
        ));
        $activity->save(new ActivityRecord(
            $child,
            $now - 1000,
            $now - 1000,
            $now - 800,
            1,
            'Cats - Browser',
            'video.example'
        ));
    }

    public function testFreshInstallGivesEmptyLists(): void
    {
        $noon = $this->freezeAtNoon();

        $this->assertSame(
            [
                'alerts' => [],
                'rules' => ['limit_reached' => true, 'offline_minutes' => 60, 'unclassified_minutes' => 30],
                'email_configured' => false,
            ],
            $this->get('/alerts')
        );
        $this->assertSame(['days' => 30, 'children' => []], $this->get('/trends'));
        $this->assertSame(
            ['from' => $noon->modify('-7 days')->getTimestamp(), 'to' => $noon->getTimestamp(), 'children' => []],
            $this->get('/report')
        );
        $this->assertSame(['window_days' => 14, 'suggestions' => []], $this->get('/suggestions'));
        $this->assertSame(['entries' => []], $this->get('/audit'));
    }

    public function testAlertsListOpenAlertsAndRules(): void
    {
        $this->override('mail.settings', new \stdClass()); // anything but null: email is set up
        $alerts = $this->service(AlertRepositoryInterface::class);
        $alerts->raise(new Alert(null, AlertType::LimitReached, 'seen', 'Already seen.', 100));
        $alerts->acknowledge((int) $alerts->unacknowledged()[0]->id, 150);
        $alerts->raise(new Alert(null, AlertType::TimeRequest, 'open', 'ana asks for more time', 200));
        $id = $alerts->unacknowledged()[0]->id;
        $config = $this->service(ConfigRepositoryInterface::class);
        $config->setGlobalConfig(AlertRules::KEY_LIMIT_REACHED, '0');
        $config->setGlobalConfig(AlertRules::KEY_OFFLINE_MINUTES, '0');
        $config->setGlobalConfig(AlertRules::KEY_UNCLASSIFIED_MINUTES, '45');

        $this->assertSame(
            [
                'alerts' => [[
                    'id' => $id,
                    'type' => 'time_request',
                    'message' => 'ana asks for more time',
                    'created_at' => 200,
                ]],
                'rules' => ['limit_reached' => false, 'offline_minutes' => 0, 'unclassified_minutes' => 45],
                'email_configured' => true,
            ],
            $this->get('/alerts')
        );
    }

    public function testTrendsClampDaysAndIgnoreArrays(): void
    {
        $noon = $this->freezeAtNoon();
        $this->seedActivity('ana', $noon->getTimestamp());

        $data = $this->get('/trends?days=2');

        $this->assertSame(
            [
                'days' => 2,
                'children' => [[
                    'child' => 'ana',
                    'total_seconds' => 920,
                    'last_7_seconds' => 920,
                    'average_seconds' => 460,
                    'per_day' => [
                        ['date' => $noon->modify('-1 day')->format('Y-m-d'), 'seconds' => 0],
                        ['date' => $noon->format('Y-m-d'), 'seconds' => 920],
                    ],
                ]],
            ],
            $data
        );
        foreach (['?days=100000' => 90, '?days=-3' => 1, '?days[]=3' => 30] as $query => $days) {
            $data = $this->get("/trends$query");
            $this->assertSame($days, $data['days'], $query);
            $this->assertCount($days, $data['children'][0]['per_day'], $query);
        }
    }

    public function testReportSuggestionsAndAudit(): void
    {
        $noon = $this->freezeAtNoon();
        $this->seedActivity('ana', $noon->getTimestamp());
        $mum = (int) $this->createParent('mum')->id;
        $token = $this->connection->queryFirstRow('SELECT id FROM parent_tokens');
        $this->assertNotNull($token);
        $audit = $this->service(AuditLogger::class);
        $audit->record($mum, 'AddClass', 'Games', 'from the console', 100);
        $audit->record($mum, 'AddClass', 'Fun', 'from the phone', 200, (int) $token['id']);

        $this->assertSame(
            [[
                'child' => 'ana',
                'active_seconds' => 920,
                'by_class' => [['name' => 'Default', 'seconds' => 920]],
                'top_sites' => [['site' => 'video.example', 'seconds' => 200]],
            ]],
            $this->get('/report')['children']
        );
        $this->assertSame(
            [
                [
                    'name' => 'Blockcraft',
                    'pattern' => '.*Blockcraft.*',
                    'seconds' => 720,
                    'title_count' => 1,
                    'examples' => ['Level 1 - Blockcraft'],
                ],
                [
                    'name' => 'Browser',
                    'pattern' => '.*Browser.*',
                    'seconds' => 200,
                    'title_count' => 1,
                    'examples' => ['Cats - Browser'],
                ],
            ],
            $this->get('/suggestions')['suggestions']
        );
        $entries = $this->get('/audit')['entries'];
        $this->assertSame(
            [
                [
                    'id' => $entries[0]['id'] ?? null,
                    'at' => 200,
                    'action' => 'AddClass',
                    'subject' => 'Fun',
                    'detail' => 'from the phone',
                    'parent' => 'mum',
                    'token' => 'Phone',
                ],
                [
                    'id' => $entries[1]['id'] ?? null,
                    'at' => 100,
                    'action' => 'AddClass',
                    'subject' => 'Games',
                    'detail' => 'from the console',
                    'parent' => 'mum',
                    'token' => null,
                ],
            ],
            $entries
        );
        $this->assertIsInt($entries[0]['id']);
        $this->assertGreaterThan($entries[1]['id'], $entries[0]['id']);
    }
}
