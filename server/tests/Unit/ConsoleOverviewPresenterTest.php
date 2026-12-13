<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\BudgetStatusView;
use Zieren\WYT\Application\ViewModel\ChildStatusView;
use Zieren\WYT\Application\ViewModel\ConsoleOverviewPresenter;

/** The cards, the Needs attention rows and the wizard of '/' from the answers of ParentApi::overview() and setup(). */
final class ConsoleOverviewPresenterTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function overview(): array
    {
        return [
            'date' => '2027-01-15',
            'time_zone' => 'UTC',
            'children' => [
                [
                    'id' => 'ana', 'last_seen_at' => 1800000000, 'live' => true,
                    'now' => ['title' => 'Level 2', 'class' => 'Games', 'site' => 's.example'],
                    'client_error' => 'Ana broke',
                    'limits' => [
                        ['limit_id' => 1, 'name' => 'Total', 'remaining_seconds' => 1800, 'locked' => false, 'opens_at' => null],
                        ['limit_id' => 2, 'name' => 'Games', 'remaining_seconds' => 0, 'locked' => true, 'opens_at' => '17:00'],
                    ],
                ],
                ['id' => 'ben', 'last_seen_at' => null, 'live' => false, 'now' => null, 'client_error' => '', 'limits' => []],
            ],
            'attention' => [
                ['type' => 'client_error', 'child' => 'ana', 'message' => 'Ana broke'],
                ['type' => 'limit_locked', 'child' => 'ana', 'limit_id' => 2, 'limit' => 'Games'],
                ['type' => 'unclassified', 'child' => 'ben', 'app' => 'Tube', 'seconds' => 179],
                ['type' => 'unassigned_account', 'account_id' => 4, 'name' => 'guest', 'device' => 'Study PC'],
            ],
        ];
    }

    public function testACardShowsTheStatusAsTheTemplateReadsIt(): void
    {
        $children = (new ConsoleOverviewPresenter())->children(self::overview(), new DateTimeZone('Asia/Tokyo'));

        $this->assertSame(['ana', 'ben'], array_keys($children));
        $ana = $children['ana'];
        $this->assertInstanceOf(ChildStatusView::class, $ana);
        $this->assertSame('2027-01-15 17:00:00', $ana->lastSeen);
        $this->assertSame(1800000000, $ana->lastSeenAt);
        $this->assertTrue($ana->isLive);
        $this->assertSame(['Level 2', 'Games', 's.example'], [$ana->nowTitle, $ana->nowClass, $ana->nowSite]);
        $this->assertSame('Ana broke', $ana->unackedError);
        $this->assertEquals(
            [new BudgetStatusView('Total', 1800, false, null, 1), new BudgetStatusView('Games', 0, true, '17:00', 2)],
            $ana->budgets
        );
    }

    public function testAChildNotSeenIsOfflineWithoutALastSeenTimeOrANowLine(): void
    {
        $ben = (new ConsoleOverviewPresenter())->children(self::overview(), new DateTimeZone('UTC'))['ben'];

        $this->assertNull($ben->lastSeen);
        $this->assertFalse($ben->isLive);
        $this->assertNull($ben->nowTitle);
        $this->assertSame('', $ben->unackedError);
        $this->assertSame([], $ben->budgets);
    }

    public function testTheRowsOfNeedsAttentionCarryWhatTheirTextNeedsAndLeaveOutTheAccounts(): void
    {
        $rows = (new ConsoleOverviewPresenter())->attention(self::overview()['attention']);

        $this->assertSame(
            [
                ['type' => 'client_error', 'child' => 'ana', 'error' => 'Ana broke'],
                ['type' => 'limit_locked', 'child' => 'ana', 'limit' => 'Games'],
                ['type' => 'unclassified', 'child' => 'ben', 'app' => 'Tube', 'minutes' => 2],
            ],
            $rows
        );
    }

    public function testTheWizardAsksForAChildThenForTheLimitThenGoesAway(): void
    {
        $presenter = new ConsoleOverviewPresenter();

        $this->assertSame(
            ['needed' => true, 'firstChild' => null, 'totalLimitId' => null, 'totalLimitSet' => false],
            $presenter->wizard(['first_child' => null])
        );
        $this->assertSame(
            ['needed' => true, 'firstChild' => 'ana', 'totalLimitId' => 3, 'totalLimitSet' => false],
            $presenter->wizard(['first_child' => ['id' => 'ana', 'total_limit_id' => 3, 'daily_minutes' => null]])
        );
        $this->assertSame(
            ['needed' => false, 'firstChild' => 'ana', 'totalLimitId' => 3, 'totalLimitSet' => true],
            $presenter->wizard(['first_child' => ['id' => 'ana', 'total_limit_id' => 3, 'daily_minutes' => 0]])
        );
    }
}
