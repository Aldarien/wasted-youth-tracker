<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\ConfigManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

/** The daily minutes of a limit: what the form says about them and what a new child starts with. */
final class LimitsFormUiTest extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
    }

    private function page(): string
    {
        return (string) $this->request($this->app, 'GET', '/children/kevin')->getBody();
    }

    /** The global default `total_limit_minutes_day` is what a new child's Total limit starts with. */
    public function testANewChildStartsWithTheDefaultTotalMinutes(): void
    {
        $this->app->getContainer()?->get(ConfigManagementServiceInterface::class)
            ->setGlobalConfig('total_limit_minutes_day', '90');
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('ana');

        $this->assertSame(['minutes_day' => '90'], $this->totalLimitConfig('ana'));
    }

    /** No minutes gives the same time as 0, and still lets time windows alone be set. */
    public function testADefaultOfZeroIsNotCopied(): void
    {
        $config = $this->app->getContainer()?->get(ConfigManagementServiceInterface::class);
        $users = $this->app->getContainer()?->get(UserManagementServiceInterface::class);
        $this->assertSame([], $this->totalLimitConfig('kevin'), 'the seeded default');

        $config->setGlobalConfig('total_limit_minutes_day', '00');
        $users->addUser('ana');

        $this->assertSame([], $this->totalLimitConfig('ana'));
    }

    /** A value that is no number of minutes would break the time calculation, so it is not copied. */
    public function testADefaultThatIsNotANumberOfMinutesIsNotCopied(): void
    {
        $config = $this->app->getContainer()?->get(ConfigManagementServiceInterface::class);
        $users = $this->app->getContainer()?->get(UserManagementServiceInterface::class);
        foreach (['ana' => '2h', 'ben' => '-5', 'cora' => '1.5'] as $child => $value) {
            $config->setGlobalConfig('total_limit_minutes_day', $value);
            $users->addUser($child);

            $this->assertSame([], $this->totalLimitConfig($child), $value);
        }
    }

    /** A daily limit of 0 set by the parent counts as set; the default of 0 does not. */
    public function testTheFirstRunStepsStillAskForADailyLimitAfterAddingAChild(): void
    {
        $dashboard = fn (): string => (string) $this->request($this->app, 'GET', '/')->getBody();
        $this->assertStringContainsString('value="Set daily time limit"', $dashboard());

        $limits = $this->app->getContainer()?->get(LimitManagementServiceInterface::class);
        $limits->setLimitConfig('kevin', $this->totalLimitId('kevin'), 'minutes_day', '0');

        $this->assertStringNotContainsString('value="Set daily time limit"', $dashboard());
    }

    public function testAllowTodayDoesNotUndoBlockNowAndTheButtonsSaySo(): void
    {
        $limit = $this->totalLimitId('kevin');
        $this->app->getContainer()?->get(LimitManagementServiceInterface::class)
            ->setLimitConfig('kevin', $limit, 'minutes_day', '60');
        $form = ['userId' => 'kevin', 'limitId' => (string) $limit];
        $this->request($this->app, 'POST', '/', $form + ['quickBlock' => '1', 'duration' => 'today']);
        $this->request($this->app, 'POST', '/', $form + ['unlockOverride' => '1', 'overrideDate' => date('Y-m-d')]);

        $html = $this->page();
        $dashboard = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringContainsString('title="Takes away the Block now of today and lifts the locked setting of the Total limit', $dashboard);
        $this->assertStringContainsString('0 min left', $html);
        $this->assertStringContainsString(
            'title="Takes away the Block now of today and lifts the locked setting of the Total limit, so the usual daily minutes apply again. It adds no minutes and opens no time windows. Block now with Forever is not undone: change the daily minutes instead. To give time today, set minutes for today under Time limits: that is the total for the day, time already used included. Closed time windows and other limits still apply."',
            $html
        );
        $this->assertStringContainsString(
            'title="Takes away a zero-minute block on that date (what Block now sets) and lifts the locked setting of this limit, so the usual daily minutes apply again. It adds no minutes and opens no time windows. Block now with Forever is not undone: change the daily minutes instead. To give time on that date, use Set minutes: that is the total for the day, time already used included. Closed time windows and other limits still apply. To change the hours, use Set slots."',
            $html
        );
    }

    private function totalLimitId(string $child): int
    {
        return (int) $this->connection->queryFirstRow('SELECT total_limit_id FROM users WHERE id = %s', $child)['total_limit_id'];
    }

    /** @return array<string, string> */
    private function totalLimitConfig(string $child): array
    {
        return $this->app->getContainer()?->get(ConfigRepositoryInterface::class)->getLimitConfig($this->totalLimitId($child));
    }

    public function testTheTipSaysThatNoMinutesMeansNoTimeUnlessWindowsAreSet(): void
    {
        $html = $this->page();

        $this->assertStringNotContainsString('unlimited', $html);
        $this->assertStringContainsString(
            'Empty means no time at all, unless allowed time windows are set: then only the windows restrict that day.',
            $html
        );
        $this->assertStringContainsString(
            'A weekday value or a one-off change replaces this number, and a weekly cap can leave less.',
            $html
        );
    }

    public function testTheEmptyFieldSaysNoTimeOrThatOnlyTheWindowsCount(): void
    {
        $limits = $this->app->getContainer()?->get(LimitManagementServiceInterface::class);
        $games = $limits->addLimit('kevin', 'Games');

        $this->assertStringContainsString('placeholder="no time"', $this->page());
        $this->assertStringNotContainsString('placeholder="only time windows"', $this->page());

        $limits->setLimitConfig('kevin', $games, 'times', '14:00-16:00');

        $this->assertStringContainsString('placeholder="only time windows"', $this->page());
    }

    /** Weekday settings give time on their days, so the empty field must not say "no time". */
    public function testTheEmptyFieldSaysThatWeekdaySettingsDecide(): void
    {
        $limits = $this->app->getContainer()?->get(LimitManagementServiceInterface::class);
        $total = $this->totalLimitId('kevin');
        foreach (['times_sat' => '14:00-16:00', 'minutes_mon' => '30'] as $key => $value) {
            $limits->setLimitConfig('kevin', $total, $key, $value);

            $this->assertStringContainsString('placeholder="depends on the weekday"', $this->page(), $key);
            $this->assertStringNotContainsString('placeholder="no time"', $this->page(), $key);

            $limits->clearLimitConfig('kevin', $total, $key);
        }
    }

    /** Usual windows hold every day without weekday minutes; weekday minutes change that. */
    public function testWeekdayMinutesBesideUsualWindowsAreNotCalledOnlyTimeWindows(): void
    {
        $limits = $this->app->getContainer()?->get(LimitManagementServiceInterface::class);
        $total = $this->totalLimitId('kevin');
        $limits->setLimitConfig('kevin', $total, 'times', '14:00-16:00');
        $limits->setLimitConfig('kevin', $total, 'times_sat', '10:00-12:00');

        $this->assertStringContainsString('placeholder="only time windows"', $this->page());

        $limits->setLimitConfig('kevin', $total, 'minutes_sun', '30');

        $this->assertStringContainsString('placeholder="depends on the weekday"', $this->page());
    }
}
