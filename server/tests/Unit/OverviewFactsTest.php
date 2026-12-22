<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\OverviewAttention;
use Zieren\WYT\Application\Service\SetupFacts;
use Zieren\WYT\Application\ViewModel\BudgetStatusView;
use Zieren\WYT\Application\ViewModel\ChildStatusView;
use Zieren\WYT\Application\ViewModel\DashboardView;
use Zieren\WYT\Application\ViewModel\SetupProgressView;
use Zieren\WYT\Domain\Entity\User;

/** The two rules the overview answer and the console share: what needs attention, and how far the setup is. */
final class OverviewFactsTest extends TestCase
{
    private static function childStatus(string $error, BudgetStatusView ...$budgets): ChildStatusView
    {
        return new ChildStatusView(null, false, null, null, null, $error, array_values($budgets));
    }

    /** @param array<string, ChildStatusView> $children */
    private static function view(array $children, int $unclassified): DashboardView
    {
        $rows = [];
        foreach (array_keys($children) as $child) {
            for ($i = 1; $i <= $unclassified; $i++) {
                $rows[] = ['user' => $child, 'app' => "App$i", 'seconds' => 60 * $i];
            }
        }
        return new DashboardView(new SetupProgressView(true, false, false, false), count($children), 1, 0, [], $rows, $children);
    }

    public function testAttentionListsEachChildsErrorAndLockedLimitsThenTheFirstFiveUnsortedApps(): void
    {
        $users = [new User('ana', 1), new User('ben', 2)];
        $view = self::view([
            'ana' => self::childStatus('Ana broke', new BudgetStatusView('Total', 100, false, null, 1), new BudgetStatusView('Games', 0, true, null, 7)),
            'ben' => self::childStatus('Ben broke', new BudgetStatusView('Play', 0, true, null, 8)),
        ], 4);

        $items = OverviewAttention::from($users, $view);

        $this->assertSame(
            [
                ['type' => 'client_error', 'child' => 'ana', 'message' => 'Ana broke'],
                ['type' => 'limit_locked', 'child' => 'ana', 'limit_id' => 7, 'limit' => 'Games'],
                ['type' => 'client_error', 'child' => 'ben', 'message' => 'Ben broke'],
                ['type' => 'limit_locked', 'child' => 'ben', 'limit_id' => 8, 'limit' => 'Play'],
                ['type' => 'unclassified', 'child' => 'ana', 'app' => 'App1', 'seconds' => 60],
                ['type' => 'unclassified', 'child' => 'ana', 'app' => 'App2', 'seconds' => 120],
                ['type' => 'unclassified', 'child' => 'ana', 'app' => 'App3', 'seconds' => 180],
                ['type' => 'unclassified', 'child' => 'ana', 'app' => 'App4', 'seconds' => 240],
                ['type' => 'unclassified', 'child' => 'ben', 'app' => 'App1', 'seconds' => 60],
            ],
            $items
        );
    }

    public function testNothingToReportGivesNoItems(): void
    {
        $view = self::view(['ana' => self::childStatus('', new BudgetStatusView('Total', 100, false, null, 1))], 0);

        $this->assertSame([], OverviewAttention::from([new User('ana', 1)], $view));
    }

    public function testSetupHasNoFirstChildOnAFreshInstall(): void
    {
        $this->assertSame(['first_child' => null], SetupFacts::of([], []));
    }

    public function testSetupNamesTheFirstChildItsTotalLimitAndItsDailyMinutes(): void
    {
        $users = [new User('ana', 3), new User('ben', 9)];
        $limits = [
            'ana' => [3 => ['name' => 'Total', 'is_total' => true, 'minutes_day' => '120']],
            'ben' => [9 => ['name' => 'Total', 'is_total' => true]],
        ];

        $this->assertSame(
            ['first_child' => ['id' => 'ana', 'total_limit_id' => 3, 'daily_minutes' => 120]],
            SetupFacts::of($users, $limits)
        );
    }

    public function testNoMinutesYetIsNullAndZeroMinutesIsSet(): void
    {
        $users = [new User('ana', 3), new User('ben', 9)];

        $this->assertSame(
            ['first_child' => ['id' => 'ana', 'total_limit_id' => 3, 'daily_minutes' => null]],
            SetupFacts::of($users, ['ana' => [3 => ['name' => 'Total', 'is_total' => true]], 'ben' => [9 => ['name' => 'Total', 'minutes_day' => '90']]])
        );
        $this->assertSame(
            ['first_child' => ['id' => 'ana', 'total_limit_id' => 3, 'daily_minutes' => 0]],
            SetupFacts::of($users, ['ana' => [3 => ['name' => 'Total', 'minutes_day' => '0']]])
        );
    }

    public function testAChildWithoutATotalLimitHasNoMinutes(): void
    {
        $this->assertSame(
            ['first_child' => ['id' => 'ana', 'total_limit_id' => null, 'daily_minutes' => null]],
            SetupFacts::of([new User('ana')], ['ana' => [4 => ['name' => 'Games', 'minutes_day' => '10']]])
        );
    }
}
