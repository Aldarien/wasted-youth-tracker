<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/** P4-3 (charts, CSV export) and P4-5 (rule suggestions) against the real SQL and routes. */
final class ChartsAndExportTest extends WebTestCase
{
    private App $app;
    private PdoActivityRepository $activity;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $users = $this->app->getContainer()?->get(UserManagementServiceInterface::class);
        $users->addUser('kid');
        $users->addUser('sis');
        $this->activity = new PdoActivityRepository($this->connection);
    }

    private function add(string $user, int $from, int $to, string $title, int $classId = 1, ?string $host = null): void
    {
        $this->connection->insert('activity', [
            'user' => $user, 'seq' => 1, 'from_ts' => $from, 'to_ts' => $to,
            'class_id' => $classId, 'title' => $title, 'hostname' => $host,
        ]);
    }

    private function body(string $path): string
    {
        return (string) $this->request($this->app, 'GET', $path)->getBody();
    }

    public function testQueryIntervalsOverlapsWindowForOneUserOnly(): void
    {
        $this->add('kid', 100, 200, 'inside');
        $this->add('kid', 50, 150, 'straddles start');
        $this->add('kid', 190, 400, 'straddles end');
        $this->add('kid', 10, 90, 'before');
        $this->add('kid', 300, 400, 'after');
        $this->add('kid', 120, 130, '');
        $this->add('sis', 120, 130, 'someone else');

        $rows = $this->activity->queryIntervals('kid', 100, 250);

        $this->assertSame([[50, 150], [100, 200], [190, 400]], $rows);
    }

    public function testHistoryPagesWalkAllRowsWithoutRepeatsOrGaps(): void
    {
        foreach (['b', 'a', 'c'] as $title) {
            $this->add('kid', 1000, 1060, $title);
        }
        $this->add('kid', 2000, 2060, 'd', 1, 'example.com');

        $first = $this->activity->queryHistoryPage('kid', 0, 5000, PHP_INT_MIN, '', 2);
        $last = end($first);
        $second = $this->activity->queryHistoryPage('kid', 0, 5000, $last['from'], $last['title'], 2);

        $this->assertSame(['a', 'b'], array_column($first, 'title'));
        $this->assertSame(['c', 'd'], array_column($second, 'title'));
        $this->assertSame('Default', $first[0]['class']);
        $this->assertSame('example.com', $second[1]['hostname']);
        $this->assertNull($first[0]['hostname']);
        $this->assertSame(60, $first[0]['to'] - $first[0]['from']);
    }

    public function testChartsPageRendersInlineSvgWithoutScriptsOrInlineStyles(): void
    {
        $now = time();
        $this->add('kid', $now - 3600, $now - 600, 'game');

        $page = $this->body('/charts?days=7');

        $this->assertStringContainsString('<svg class="trend-chart"', $page);
        $this->assertStringContainsString('<polyline', $page);
        $this->assertStringContainsString('Children side by side', $page);
        $this->assertStringNotContainsString('<script', $page);
        $this->assertStringNotContainsString(' style=', $page);
        $this->assertStringContainsString('/export/activity.csv?days=7&amp;user=kid', $page);
    }

    public function testChartsPageIsProtectedByTheParentLogin(): void
    {
        $this->session->logout();

        $response = $this->request($this->app, 'GET', '/charts');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
    }

    public function testCsvExportIsProtectedByTheParentLogin(): void
    {
        $this->session->logout();

        $response = $this->request($this->app, 'GET', '/export/activity.csv');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertStringNotContainsString('child,start', (string) $response->getBody());
    }

    public function testCsvExportStreamsEscapedRowsAndIsAudited(): void
    {
        $now = time();
        $this->add('kid', $now - 3600, $now - 3500, '=1+1', 1, 'example.com');
        $this->add('sis', $now - 3000, $now - 2900, 'Homework, "math"');

        $response = $this->request($this->app, 'GET', '/export/activity.csv?days=7');
        $csv = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/csv', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('attachment; filename="activity-', $response->getHeaderLine('Content-Disposition'));
        $this->assertStringContainsString("child,start,end,seconds,app_group,title,site\r\n", $csv);
        $this->assertStringContainsString(",100,Default,'=1+1,example.com\r\n", $csv);
        $this->assertStringContainsString('"Homework, ""math"""', $csv);

        $audit = $this->connection->query("SELECT parent_id, subject FROM audit_log WHERE action = 'ExportActivityCsv'");
        $this->assertCount(1, $audit);
        $this->assertSame('all children', $audit[0]['subject']);
        $this->assertNotNull($audit[0]['parent_id']);
    }

    public function testCsvExportCanBeLimitedToOneChildAndRejectsUnknownOnes(): void
    {
        $now = time();
        $this->add('kid', $now - 3600, $now - 3500, 'one');
        $this->add('sis', $now - 3600, $now - 3500, 'two');

        $csv = $this->body('/export/activity.csv?user=sis');
        $this->assertStringContainsString('two', $csv);
        $this->assertStringNotContainsString('one', $csv);

        $this->assertSame(404, $this->request($this->app, 'GET', '/export/activity.csv?user=nobody')->getStatusCode());
    }

    public function testSuggestionsPageListsGroupsAndOffersOneClickCreation(): void
    {
        $now = time();
        $this->add('kid', $now - 7200, $now - 3600, 'Level 3 - Minecraft');

        $page = $this->body('/suggestions');

        $this->assertStringContainsString('Minecraft', $page);
        $this->assertStringContainsString('name="addRuleFromSuggestion"', $page);
        $this->assertStringContainsString('value=".*Minecraft.*"', $page);
        $this->assertStringContainsString('name="_csrf"', $page);
    }

    public function testCreatingARuleFromASuggestionClassifiesTheTitleAndIsAudited(): void
    {
        $response = $this->request($this->app, 'POST', '/', [
            'addRuleFromSuggestion' => '1', 'className' => 'Minecraft', 'priority' => '10', 'pattern' => '.*Minecraft.*',
        ]);

        $this->assertSame(303, $response->getStatusCode());
        $rule = $this->connection->queryFirstRow(
            'SELECT re FROM classification JOIN classes ON classes.id = classification.class_id WHERE classes.name = %s',
            'Minecraft'
        );
        $this->assertSame('.*Minecraft.*', $rule['re']);
        $audit = $this->connection->query("SELECT action FROM audit_log WHERE action = 'CreateRuleFromSuggestionCommand'");
        $this->assertCount(1, $audit);
    }

    public function testAnInvalidSuggestionPatternIsRejectedWithoutCreatingAnything(): void
    {
        $response = $this->request($this->app, 'POST', '/', [
            'addRuleFromSuggestion' => '1', 'className' => 'Broken', 'priority' => '10', 'pattern' => '(unclosed',
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([], $this->connection->query('SELECT id FROM classes WHERE name = %s', 'Broken'));
    }
}
