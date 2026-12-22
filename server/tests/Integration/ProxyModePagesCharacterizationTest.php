<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/**
 * Every console page in proxy mode (no session, no parent API routes), pinned before the pages move: they must
 * still answer without a token or a logged-in parent. One child with an activity and an alert is enough to see
 * that each page reads its data.
 */
final class ProxyModePagesCharacterizationTest extends WebTestCase
{
    public function testEveryPageAnswersWithoutASessionAndShowsItsData(): void
    {
        $app = $this->buildApp('proxy');
        $container = $app->getContainer();
        $this->assertNotNull($container);
        $container->get(UserManagementServiceInterface::class)->addUser('ana');
        $now = time();
        (new PdoActivityRepository($this->connection))
            ->save(new ActivityRecord('ana', 1, $now - 600, $now - 60, 1, 'Level 1 - Blockcraft', 'blockcraft.example'));
        $container->get(AlertRepositoryInterface::class)
            ->raise(new Alert(null, AlertType::TimeRequest, 'k:1', 'ana asks for more time', $now - 30));

        $expected = [
            '/' => ['Needs attention', 'data-dismiss-key="ana|Blockcraft"', 'ana asks for more time'],
            '/children/ana' => ['<title>Wasted Youth Tracker - ana</title>', 'data-tab="history"', 'Level 1 - Blockcraft'],
            '/alerts' => ['ana asks for more time', 'name="approveTimeRequest"'],
            '/report' => ['Weekly report', 'ana'],
            '/charts?days=7' => ['<svg class="trend-chart"', 'Children side by side'],
            '/suggestions' => ['name="addRuleFromSuggestion"', 'value="Blockcraft"'],
            '/patterns/preview?regex=Blockcraft' => ['data-pattern="Blockcraft"'],
        ];
        foreach ($expected as $path => $facts) {
            $response = $this->request($app, 'GET', $path);
            $this->assertSame(200, $response->getStatusCode(), $path);
            foreach ($facts as $fact) {
                $this->assertStringContainsString($fact, (string) $response->getBody(), "$path: $fact");
            }
        }

        $live = $this->request($app, 'GET', '/alerts/live');
        $this->assertSame(200, $live->getStatusCode());
        $answer = json_decode((string) $live->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $answer['count']);
        $this->assertStringContainsString('ana asks for more time', $answer['banner']);
        $this->assertStringContainsString('ana asks for more time', $answer['list']);

        $this->assertSame(204, $this->request($app, 'GET', '/patterns/check?regex=steam')->getStatusCode());
        $this->assertSame(204, $this->request($app, 'GET', '/patterns/check')->getStatusCode());

        $missing = $this->request($app, 'GET', '/children/nobody');
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame('No such child.', (string) $missing->getBody());
    }

    public function testTheExportWorksWithoutASessionAndTheAuditNamesNoParent(): void
    {
        $app = $this->buildApp('proxy');
        $container = $app->getContainer();
        $this->assertNotNull($container);
        $container->get(UserManagementServiceInterface::class)->addUser('ana');
        $now = time();
        (new PdoActivityRepository($this->connection))->save(new ActivityRecord('ana', 1, $now - 600, $now - 60, 1, 'Level 1 - Blockcraft'));

        $response = $this->request($app, 'GET', '/export/activity.csv?days=7');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString("child,start,end,seconds,app_group,title,site\r\nana,", (string) $response->getBody());
        $rows = $this->connection->query("SELECT parent_id, token_id FROM audit_log WHERE action = 'ExportActivityCsv'");
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['parent_id']);
        $this->assertNull($rows[0]['token_id']);
    }
}
