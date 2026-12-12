<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\ChildPagePresenter;

/** The child page's variables from the answer of ParentApi::child(): the keyed shapes child.twig and its partials read. */
final class ChildPagePresenterTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function child(array $override = []): array
    {
        return $override + [
            'id' => 'ana',
            'status' => [
                'last_seen_at' => 1_700_000_000,
                'live' => true,
                'now' => ['title' => 'Level 1', 'class' => 'Default', 'site' => 'blockcraft.example'],
                'client_error' => 'broke',
                'limits' => [
                    ['limit_id' => 4, 'name' => 'Total', 'remaining_seconds' => 600, 'locked' => false, 'opens_at' => '23:00'],
                ],
            ],
            'limits' => [
                ['limit_id' => 4, 'name' => 'Total', 'is_total' => true, 'settings' => [['key' => 'minutes_day', 'value' => '120']]],
                ['limit_id' => 9, 'name' => 'Games', 'is_total' => false, 'settings' => [
                    ['key' => 'locked', 'value' => '1'], ['key' => 'minutes_day', 'value' => '10'],
                ]],
            ],
            'settings' => [['key' => 'theme', 'value' => 'dark'], ['key' => 'warn_seconds', 'value' => '240']],
            'access' => ['lists' => ['block_site' => []], 'only_allowed_sites' => false, 'only_allowed_apps' => true, 'time_up' => 'lock', 'on_return' => 'none'],
            'accounts' => [['account_id' => 3, 'name' => 'ana-pc', 'last_seen_at' => 1_700_000_100, 'device' => 'Study PC']],
            'history' => ['page' => 2, 'has_older' => true, 'days' => [
                ['date' => '2023-11-14', 'entries' => [
                    ['from' => 1_700_000_000, 'to' => 1_700_000_020, 'class' => 'Default', 'title' => 'Quick', 'site' => null, 'device' => null, 'process' => null, 'path' => null, 'url' => null],
                    ['from' => 1_699_990_000, 'to' => 1_699_990_150, 'class' => 'Games', 'title' => 'Long', 'site' => 'x.example', 'device' => 'Study PC', 'process' => 'g.exe', 'path' => null, 'url' => null],
                ]],
            ]],
        ];
    }

    public function testTheChildAndItsTotalLimitComeFromTheIsTotalFlag(): void
    {
        $view = (new ChildPagePresenter())->present(self::child());

        $this->assertSame(['id' => 'ana', 'totalLimitId' => 4], $view['child']);
    }

    public function testAChildWithoutATotalLimitHasNoTotalLimitId(): void
    {
        $view = (new ChildPagePresenter())->present(self::child(['limits' => []]));

        $this->assertNull($view['child']['totalLimitId']);
        $this->assertSame(['ana' => []], $view['limits']);
    }

    public function testLimitsAreKeyedByIdAndSettingsBackToTheirKeys(): void
    {
        $view = (new ChildPagePresenter())->present(self::child());

        $this->assertSame([
            'ana' => [
                4 => ['name' => 'Total', 'is_total' => true, 'minutes_day' => '120'],
                9 => ['name' => 'Games', 'is_total' => false, 'locked' => '1', 'minutes_day' => '10'],
            ],
        ], $view['limits']);
        $this->assertSame(['ana' => ['theme' => 'dark', 'warn_seconds' => '240']], $view['userConfig']);
    }

    public function testTheStatusReadsAsTheDashboardGaveIt(): void
    {
        $status = (new ChildPagePresenter())->present(self::child())['status'];

        $this->assertSame(date('Y-m-d H:i:s', 1_700_000_000), $status['lastSeen']);
        $this->assertTrue($status['isLive']);
        $this->assertSame('Level 1', $status['nowTitle']);
        $this->assertSame('Default', $status['nowClass']);
        $this->assertSame('blockcraft.example', $status['nowSite']);
        $this->assertSame('broke', $status['unackedError']);
        $this->assertSame(
            [['name' => 'Total', 'remainingSeconds' => 600, 'locked' => false, 'opensAt' => '23:00']],
            $status['budgets']
        );
    }

    public function testAnOfflineChildThatWasNeverSeenHasNoLastSeenAndNoNow(): void
    {
        $status = (new ChildPagePresenter())->present(self::child(['status' => [
            'last_seen_at' => null, 'live' => false, 'now' => null, 'client_error' => '', 'limits' => [],
        ]]))['status'];

        $this->assertNull($status['lastSeen']);
        $this->assertFalse($status['isLive']);
        $this->assertNull($status['nowTitle']);
        $this->assertNull($status['nowSite']);
        $this->assertSame([], $status['budgets']);
    }

    public function testTheScopeCarriesTheChildAsItsIdAndLabel(): void
    {
        $scope = (new ChildPagePresenter())->present(self::child())['scope'];

        $this->assertSame('ana', $scope['id']);
        $this->assertSame('ana', $scope['label']);
        $this->assertTrue($scope['only_allowed_apps']);
        $this->assertSame('lock', $scope['time_up']);
        $this->assertSame(['block_site' => []], $scope['lists']);
    }

    public function testAccountsAreNamedAsThePageReadsThem(): void
    {
        $accounts = (new ChildPagePresenter())->present(self::child())['childAccounts'];

        $this->assertSame([['name' => 'ana-pc', 'deviceName' => 'Study PC', 'lastSeenAt' => 1_700_000_100]], $accounts);
    }

    public function testHistoryRowsGetTheirTimeAndDurationAndDaysAreKeyedByDate(): void
    {
        $history = (new ChildPagePresenter())->present(self::child())['history'];

        $this->assertSame(2, $history['page']);
        $this->assertTrue($history['hasOlder']);
        $this->assertSame(['2023-11-14'], array_keys($history['days']));
        [$quick, $long] = $history['days']['2023-11-14'];
        $this->assertSame(date('H:i', 1_700_000_000), $quick['time']);
        $this->assertSame('less than 1 min', $quick['duration']);
        $this->assertSame('3 min', $long['duration']);
        $this->assertSame('x.example', $long['site']);
        $this->assertSame('Study PC', $long['device']);
    }
}
