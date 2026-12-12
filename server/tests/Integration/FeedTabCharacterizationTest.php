<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Domain\ValueObject\WindowSource;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/**
 * The activity feed of GET / (recent window titles, apps not sorted yet, sites today) as it is today, pinned before it
 * moves onto the parent API: escaping, the caps, the grouping of windows by app, the clipping of sites to today, the
 * program links, and the forms that sort or block a window. The first rows of the feed are in
 * ConsolePageCharacterizationTest.
 */
final class FeedTabCharacterizationTest extends PageTestCase
{
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = $this->freezeAtNoon()->getTimestamp();
    }

    public function testEachRecentWindowShowsItsClassDurationProgramAndEscapedTitle(): void
    {
        [$games, $video] = $this->twoClasses();
        $this->addChild('ana');
        $this->addChild('ben');
        $anaTotal = $this->totalLimit('ana');
        $limits = $this->service(LimitManagementServiceInterface::class);
        $anaGames = $limits->addLimit('ana', 'Games');
        $benPlay = $limits->addLimit('ben', 'Play');
        $pc = $this->device('Study PC');
        $now = $this->now;
        $this->save('ana', $now - 100, $now - 10, $games, 'Level 2', 's.example', $pc, WindowSource::of('chrome.exe', 'C:\\Apps\\chrome.exe', 'https://x.example/?a=1&b=2')); // 90 s, newest
        $this->save('ana', $now - 200, $now - 140, 1, 'It\'s "x" & <i>', null, null, WindowSource::of('notepad.exe')); //                60 s
        $this->save('ana', $now - 300, $now - 280, $video, 'Short one'); //                                                              20 s
        $this->save('ben', $now - 400, $now - 350, 1, 'Ben window'); //                                                                  50 s

        $html = $this->page('/');
        $feed = $this->feed($html);
        $text = self::text($feed);

        $this->assertSame(4, substr_count($feed, 'class="activity-feed-item"'));
        // Class name, "Everything else" for the default class, durations rounded to minutes.
        $this->assertStringContainsString('ana used Level 2 on s.example Games 2 min', $text);
        $this->assertStringContainsString('ana used It\'s "x" & <i> Everything else 1 min', $text);
        $this->assertStringContainsString('ana used Short one Video less than 1 min', $text);
        $this->assertStringContainsString('ben used Ben window Everything else 1 min', $text);
        // The window title is escaped; no markup of a title survives.
        $this->assertStringContainsString('<code>It&#039;s &quot;x&quot; &amp; &lt;i&gt;</code>', $feed);
        $this->assertStringNotContainsString('<i>', $feed);
        $this->assertStringContainsString('<input type="hidden" name="title" value="It&#039;s &quot;x&quot; &amp; &lt;i&gt;">', $feed);
        // A program with a path or page address is a button with its popup; one without is plain text; none shows nothing.
        $first = $this->item($feed, 1);
        $this->assertStringContainsString('<button type="button" class="program" popovertarget="where-recent-1">chrome.exe</button>', $first);
        $this->assertStringContainsString('<small>Program path</small><span class="where">C:\\Apps\\chrome.exe</span>', $first);
        $this->assertStringContainsString('<small>Page address</small><span class="where">https://x.example/?a=1&amp;b=2</span>', $first);
        $this->assertStringContainsString('<span class="program">notepad.exe</span>', $this->item($feed, 2));
        $this->assertStringNotContainsString('class="program"', $this->item($feed, 3));
        $this->assertStringNotContainsString('class="program"', $this->item($feed, 4));
        $this->assertStringContainsString('<span class="activity-device" title="PC">Study PC</span>', $first);
        $this->assertStringNotContainsString('activity-device', $this->item($feed, 2));

        // The sort popover: the classes but the default one, the limits of that child only, hidden child and title.
        $this->assertStringContainsString('<option value="' . $games . '">Games</option>', $first);
        $this->assertStringContainsString('<option value="' . $video . '">Video</option>', $first);
        $this->assertStringNotContainsString('>Default</option>', $first);
        $this->assertStringContainsString('<option value="' . $anaTotal . '">', $first);
        $this->assertStringContainsString('<option value="' . $anaGames . '">Games</option>', $first);
        $this->assertStringNotContainsString('<option value="' . $benPlay . '">', $first);
        $this->assertStringContainsString('<input type="hidden" name="userId" value="ana">', $first);
        $this->assertStringContainsString('name="blockTitle" value="Block this window for ana"', $first);
        $this->assertStringContainsString('name="addRuleFromTitle" value="Create rule"', $first);
        $this->assertStringContainsString('<input type="hidden" name="priority" value="10">', $first);
        $this->assertStringContainsString('<option value="' . $benPlay . '">Play</option>', $this->item($feed, 4));
        $this->assertStringNotContainsString('<option value="' . $anaGames . '">Games</option>', $this->item($feed, 4));
        // The confirmation of the block button is escaped for a script string.
        $this->assertStringContainsString('It\\u0027s', $this->item($feed, 2));
    }

    public function testTheFeedShowsTheNewestFiftyWindowsOfAChildAndFiveAppsAndOffersTenTwentyFiveFifty(): void
    {
        $this->addChild('ana');
        $now = $this->now;
        for ($i = 1; $i <= 52; $i++) {
            $this->save('ana', $now - 10 * $i - 5, $now - 10 * $i, 1, sprintf('Window%02d', $i));
        }

        $html = $this->page('/');
        $feed = $this->feed($html);
        $apps = self::text($this->between($html, '<h3>Apps not sorted yet</h3>', '<h3>Sites today</h3>'));

        $this->assertSame(50, substr_count($feed, 'class="activity-feed-item"'));
        $this->assertStringContainsString('Window01', $feed);
        $this->assertStringContainsString('Window50', $feed);
        $this->assertStringNotContainsString('Window51', $feed);
        $this->assertStringNotContainsString('Window52', $feed);
        $this->assertStringContainsString('<option value="10" selected>10</option><option value="25">25</option><option value="50">50</option>', $html);
        // Five apps of a child, the newest of equal size first.
        foreach (['Window01', 'Window02', 'Window03', 'Window04', 'Window05'] as $app) {
            $this->assertStringContainsString($app . ' 1 title, e.g. ' . $app, $apps);
        }
        $this->assertStringNotContainsString('Window06', $apps);
    }

    public function testWindowsOfOneAppAreOneLineWithTheirPCsProgramsAndTheNewestTitle(): void
    {
        $this->addChild('ana');
        $pc1 = $this->device('PC one');
        $pc2 = $this->device('PC two');
        $now = $this->now;
        $word = WindowSource::of('winword.exe', 'C:\\Office\\winword.exe');
        $this->save('ana', $now - 2000, $now - 1700, 1, 'Report - Word', null, $pc1, $word); //       300 s
        $this->save('ana', $now - 1000, $now - 900, 1, 'Letter - Word', null, $pc2, $word); //        100 s, newest of the two
        $this->save('ana', $now - 600, $now - 570, 1, 'Q&A <em> - Tiny'); //                           30 s
        $this->save('ana', $now - 500, $now - 440, 1, 'Intro - Zed'); //                               60 s

        $html = $this->page('/');
        $apps = $this->between($html, '<h3>Apps not sorted yet</h3>', '<h3>Sites today</h3>');
        $text = self::text($apps);

        // Biggest first; the seconds of the titles of one app are added and shown as whole minutes.
        $wordAt = strpos($text, 'ana Word 2 titles, e.g. Letter - Word');
        $zedAt = strpos($text, 'ana Zed 1 title, e.g. Intro - Zed');
        $tinyAt = strpos($text, 'ana Tiny 1 title, e.g. Q&A <em> - Tiny');
        $this->assertNotFalse($wordAt);
        $this->assertNotFalse($zedAt);
        $this->assertNotFalse($tinyAt);
        $this->assertLessThan($zedAt, $wordAt);
        $this->assertLessThan($tinyAt, $zedAt);
        $this->assertStringContainsString('PC two, PC one 6 min ' . date('Y-m-d H:i:s', $now - 900), $text);
        $this->assertStringContainsString('— — 1 min ' . date('Y-m-d H:i:s', $now - 440), $text);
        $this->assertStringContainsString('— — 0 min ' . date('Y-m-d H:i:s', $now - 570), $text);
        // One program, once, with its path.
        $this->assertSame(1, substr_count($apps, 'popovertarget="where-app-1-1"'));
        $this->assertStringNotContainsString('where-app-1-2', $apps);
        $this->assertStringContainsString('<small>Program path</small><span class="where">C:\\Office\\winword.exe</span>', $apps);
        $this->assertStringContainsString('<code>Q&amp;A &lt;em&gt; - Tiny</code>', $apps);
        $this->assertStringContainsString('<strong>Tiny</strong>', $apps);
    }

    public function testSitesAreCountedFromMidnightWithTheirPCsProgramsAndABlockForm(): void
    {
        $this->addChild('ana');
        $this->addChild('ben');
        $pc1 = $this->device('PC one');
        $pc2 = $this->device('PC two');
        $now = $this->now;
        $midnight = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0)->getTimestamp();
        $fox = WindowSource::of('firefox.exe', null, 'https://a.example/');
        $this->save('ana', $now - 1000, $now - 940, 1, 'One', 'a.example', $pc1, $fox); //          60 s
        $this->save('ana', $now - 500, $now - 441, 1, 'Two', 'a.example', $pc2); //                 59 s, together 119 s: 1 min
        $this->save('ana', $now - 300, $now - 270, 1, 'Three', 'b.example'); //                     30 s
        $this->save('ana', $now - 200, $now - 150, 1, 'Four', 'q&a.example'); //                    50 s
        $this->save('ana', $midnight - 600, $midnight + 300, 1, 'Edge', 'edge.example'); //         only 300 s of it are today
        $this->save('ana', $midnight - 3600, $midnight - 1800, 1, 'Yesterday', 'old.example'); //   not today
        $this->save('ana', $now - 120, $now - 60, 1, 'No site');

        $html = $this->page('/');
        $sites = $this->between($html, '<h3>Sites today</h3>', '<div class="workspace-panel compact-panel" id="config"');
        $text = self::text($sites);

        $this->assertStringContainsString('PC two, PC one 1 min ' . date('H:i', $now - 440), $text);
        $this->assertStringContainsString('ana b.example — — less than 1 min ' . date('H:i', $now - 270), $text);
        $this->assertStringContainsString('ana edge.example — — 5 min ' . date('H:i', $midnight + 300), $text);
        $this->assertStringNotContainsString('old.example', $sites);
        $this->assertStringNotContainsString('ben ', $text);
        // Newest first, one row and one block form per site.
        $this->assertSame(4, substr_count($sites, '<form method="post" class="form-inline">'));
        $this->assertLessThan(strpos($text, 'b.example'), strpos($text, 'q&a.example'));
        $this->assertLessThan(strpos($text, 'a.example firefox'), strpos($text, 'b.example'));
        $this->assertLessThan(strpos($text, 'edge.example'), strpos($text, 'a.example firefox'));
        $this->assertStringContainsString('<code>q&amp;a.example</code>', $sites);
        $this->assertStringContainsString('<input type="hidden" name="accessScope" value="ana">', $sites);
        $this->assertStringContainsString('<input type="hidden" name="ruleKind" value="site">', $sites);
        $this->assertStringContainsString('<input type="hidden" name="ruleMode" value="block">', $sites);
        $this->assertStringContainsString('<input type="hidden" name="rulePattern" value="q&amp;a.example">', $sites);
        $this->assertStringContainsString('aria-label="Block q&amp;a.example for ana"', $sites);
        $this->assertStringContainsString('Block\\u0020q\\u0026a.example\\u0020for\\u0020ana', $sites);
        $this->assertStringContainsString('popovertarget="where-site-', $sites);
        $this->assertStringContainsString('<small>Page address</small><span class="where">https://a.example/</span>', $sites);
    }

    /** @return array{int, int} the ids of the classes Games and Video */
    private function twoClasses(): array
    {
        $classes = $this->service(ClassManagementServiceInterface::class);
        return [$classes->addClass('Games'), $classes->addClass('Video')];
    }

    private function totalLimit(string $child): int
    {
        return (int) $this->service(UserRepositoryInterface::class)->findById($child)?->totalLimitId;
    }

    private function device(string $name): int
    {
        return (int) $this->service(DeviceRepositoryInterface::class)->add(new Device(null, $name, null, null, 1))->id;
    }

    private function save(
        string $user,
        int $from,
        int $to,
        int $class,
        string $title,
        ?string $site = null,
        ?int $device = null,
        ?WindowSource $source = null
    ): void {
        (new PdoActivityRepository($this->connection))->save(new ActivityRecord($user, $from, $from, $to, $class, $title, $site, $device, $source));
    }

    private function feed(string $html): string
    {
        return $this->between($html, '<div class="activity-feed scroll-box" id="recent-feed">', '<h3>Apps not sorted yet</h3>');
    }

    /** The markup of the n-th feed row with its sort popover. */
    private function item(string $feed, int $n): string
    {
        $parts = explode('<div class="activity-feed-item">', $feed);
        $this->assertArrayHasKey($n, $parts);
        return $parts[$n];
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, $from);
        $end = strpos($html, $to, $start + strlen($from));
        $this->assertNotFalse($end, $to);
        return substr($html, $start, $end - $start);
    }
}
