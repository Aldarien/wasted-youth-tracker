<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\ConsoleFeedPresenter;
use Zieren\WYT\Application\ViewModel\DashboardView;
use Zieren\WYT\Application\ViewModel\SetupProgressView;

/** The feed of the console from the answer of ParentApi::activity(): the keyed rows the templates read, with the time and duration written out. */
final class ConsoleFeedPresenterTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function answer(): array
    {
        return [
            'recent' => [[
                'child' => 'ana', 'from' => 1800000000, 'to' => 1800000100, 'class' => 'Games', 'title' => 'Level 2',
                'site' => 's.example', 'device' => 'PC', 'process' => 'chrome.exe', 'path' => 'C:\\chrome.exe', 'url' => 'https://x.example/',
            ], [
                'child' => 'ben', 'from' => 1800000200, 'to' => 1800000220, 'class' => 'Default', 'title' => 'Short',
                'site' => null, 'device' => null, 'process' => null, 'path' => null, 'url' => null,
            ]],
            'unclassified' => [[
                'child' => 'ana', 'app' => 'Word', 'seconds' => 400, 'title' => 'Letter - Word', 'titles' => ['Letter - Word', 'Report - Word'],
                'last_seen_at' => 1800000500, 'devices' => ['PC two', 'PC one'], 'programs' => [['process' => 'winword.exe', 'path' => null, 'url' => null]],
            ]],
            'sites' => [[
                'child' => 'ana', 'site' => 'a.example', 'seconds' => 119, 'last_seen_at' => 1800000600,
                'devices' => ['PC one'], 'programs' => [['process' => 'firefox.exe', 'path' => null, 'url' => 'https://a.example/']],
            ]],
        ];
    }

    public function testARecentWindowGetsItsTimeInTheZoneAndItsDurationLabel(): void
    {
        $feed = (new ConsoleFeedPresenter())->feed(self::answer(), new DateTimeZone('UTC'));

        $this->assertSame([
            'user' => 'ana', 'from' => 1800000000, 'to' => 1800000100, 'time' => '08:00', 'duration' => '2 min', 'class' => 'Games',
            'title' => 'Level 2', 'site' => 's.example', 'device' => 'PC', 'process' => 'chrome.exe', 'path' => 'C:\\chrome.exe', 'url' => 'https://x.example/',
        ], $feed['recentActivity'][0]);
        $this->assertSame('less than 1 min', $feed['recentActivity'][1]['duration']);
        $this->assertNull($feed['recentActivity'][1]['site']);
        $this->assertSame('ben', $feed['recentActivity'][1]['user']);
    }

    public function testTheTimeOfARecentWindowIsThatOfTheZoneGiven(): void
    {
        $feed = (new ConsoleFeedPresenter())->feed(self::answer(), new DateTimeZone('Asia/Tokyo'));

        $this->assertSame('17:00', $feed['recentActivity'][0]['time']);
    }

    public function testAnUnsortedAppKeepsItsFactsAndShowsTheLastSeenTimeAsText(): void
    {
        $feed = (new ConsoleFeedPresenter())->feed(self::answer(), new DateTimeZone('UTC'));

        $this->assertSame([
            'user' => 'ana', 'app' => 'Word', 'seconds' => 400, 'title' => 'Letter - Word', 'titles' => ['Letter - Word', 'Report - Word'],
            'lastSeen' => date('Y-m-d H:i:s', 1800000500), 'lastSeenAt' => 1800000500, 'devices' => ['PC two', 'PC one'],
            'programs' => [['process' => 'winword.exe', 'path' => null, 'url' => null]],
        ], $feed['unclassified'][0]);
    }

    public function testASiteKeepsItsFactsUnderTheNamesOfTheTemplate(): void
    {
        $feed = (new ConsoleFeedPresenter())->feed(self::answer(), new DateTimeZone('UTC'));

        $this->assertSame([
            'user' => 'ana', 'site' => 'a.example', 'seconds' => 119, 'lastSeen' => 1800000600, 'devices' => ['PC one'],
            'programs' => [['process' => 'firefox.exe', 'path' => null, 'url' => 'https://a.example/']],
        ], $feed['perSite'][0]);
    }

    public function testTheDashboardKeepsEverythingButTheFeed(): void
    {
        $setup = new SetupProgressView(true, false, false, false);
        $dashboard = new DashboardView($setup, 2, 3, 1, [['old']], [['old']], [], [['old']]);

        $moved = $dashboard->withFeed(['recentActivity' => [['new']], 'unclassified' => [['new']], 'perSite' => [['new']]]);

        $this->assertSame([['new']], $moved->recentActivity);
        $this->assertSame([['new']], $moved->unclassified);
        $this->assertSame([['new']], $moved->perSite);
        $this->assertSame($setup, $moved->setup);
        $this->assertSame([2, 3, 1], [$moved->userCount, $moved->classCount, $moved->totalLimitCount]);
        $this->assertSame([['old']], $dashboard->recentActivity);
    }
}
