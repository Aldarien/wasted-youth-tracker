<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/**
 * The blocks of GET / as they are today, pinned before the page moves onto the parent API: Get started, Needs
 * attention, Right now, the recent titles, the unsorted apps and the sites, and the Activities tab with a
 * switch for every limit. The figures follow from PageTestCase::richConsole().
 */
final class ConsolePageCharacterizationTest extends PageTestCase
{
    public function testGetStartedAsksForAChildThenForTheTotalLimitAndThenGoesAway(): void
    {
        $this->freezeAtNoon();

        $empty = $this->page('/');
        $this->assertStringContainsString('<section class="welcome-wizard first-run-wizard">', $empty);
        $this->assertStringContainsString('Get started 1 Add a child', self::text($empty));
        $this->assertMatchesRegularExpression('~<li class="active">\s*<span>1</span>~', $empty);
        $this->assertStringContainsString('<input type="text" name="userId" required placeholder="Short ID, e.g. alex">', $empty);
        $this->assertStringContainsString('name="addUser" value="Add child"', $empty);
        $this->assertStringNotContainsString('name="configKey" value="minutes_day"', $empty);

        $this->addChild('ana');
        $total = (int) $this->service(UserRepositoryInterface::class)->findById('ana')?->totalLimitId;
        $second = $this->page('/');
        $this->assertMatchesRegularExpression('~<li class="done">\s*<span>1</span>~', $second);
        $this->assertMatchesRegularExpression('~<li class="active">\s*<span>2</span>~', $second);
        $this->assertStringContainsString('<input type="hidden" name="userId" value="ana">', $second);
        $this->assertStringContainsString('<input type="hidden" name="limitId" value="' . $total . '">', $second);
        $this->assertStringContainsString('<input type="hidden" name="configKey" value="minutes_day">', $second);
        $this->assertStringContainsString('<input type="number" name="configValue" min="0" placeholder="Daily minutes, e.g. 120" required>', $second);
        $this->assertStringContainsString('name="setLimitConfig" value="Set daily time limit"', $second);

        $this->service(LimitManagementServiceInterface::class)->setLimitConfig('ana', $total, 'minutes_day', '120');
        $done = $this->page('/');
        $this->assertStringNotContainsString('Get started', $done);
        $this->assertStringNotContainsString('welcome-wizard', $done);
    }

    public function testNeedsAttentionListsErrorsLockedLimitsAndTheFirstFiveUnsortedApps(): void
    {
        $this->richConsole();

        $html = $this->page('/');
        $section = $this->between($html, '<section class="needs-attention">', '</section>');
        $text = self::text($section);

        $this->assertStringContainsString('Needs attention', $text);
        $this->assertSame(
            [
                'ana reported an error: Ana broke',
                "ana's Games limit is locked.",
                'ana spent 12 min in Blockcraft, which no activity covers yet',
                'ana spent 3 min in Browser, which no activity covers yet',
                'ana spent 1 min in Editor, which no activity covers yet',
                'ben spent 2 min in Tube, which no activity covers yet',
                'ben spent 2 min in Inbox, which no activity covers yet',
            ],
            $this->listItems($section)
        );
        $this->assertStringNotContainsString('Room', $text, 'the first five unsorted apps only: ben has a third');
        $this->assertSame(1, substr_count($section, 'name="dismissClientError"'));
        $this->assertStringContainsString('class="attention-error"', $section);
        $this->assertStringContainsString('data-dismiss-key="ana|limit Games"', $section);
        $this->assertStringContainsString('data-dismiss-key="ana|Blockcraft"', $section);
        $this->assertStringContainsString('data-dismiss-key="ben|Tube"', $section);
        $this->assertSame(6, substr_count($section, 'class="attention-dismiss icon-button" hidden'), 'the locked limit and the five apps');
        $this->assertStringContainsString('aria-label="Hide Blockcraft for today"', $section);
        $this->assertStringContainsString('aria-label="Hide the locked Games limit of ana for today"', $section);
    }

    public function testUnassignedAccountsOfferEveryChildAndTheParentOption(): void
    {
        $fixture = $this->richConsole();

        $html = $this->page('/');
        $section = $this->between($html, '<section class="needs-attention unassigned-accounts" id="unassigned-accounts">', '</section>');

        $this->assertStringContainsString('guest on Study PC', self::text($section));
        $this->assertStringNotContainsString('ana-pc', $section, 'an assigned account is not waiting');
        $this->assertStringContainsString('<input type="hidden" name="accountId" value="' . $fixture['guest'] . '">', $section);
        $this->assertStringContainsString('<input type="hidden" name="assignAccount" value="1">', $section);
        $this->assertStringContainsString('<button type="submit" name="userId" value="ana">This is ana</button>', $section);
        $this->assertStringContainsString('<button type="submit" name="userId" value="ben">This is ben</button>', $section);
        $this->assertStringContainsString('name="untrackAccount" value="Parent / untracked"', $section);
    }

    public function testRightNowShowsEachChildAsLiveOrOfflineWithTheirLimits(): void
    {
        $fixture = $this->richConsole();
        $now = $fixture['now'];

        $html = $this->page('/');
        $cards = explode('<div class="child-card">', $this->between($html, '<section class="child-cards">', '</section>'));
        array_shift($cards);

        $this->assertCount(2, $cards);
        [$ana, $ben] = $cards;
        $this->assertStringContainsString('<h4>ana</h4>', $ana);
        $this->assertStringContainsString('<span class="child-status-pill live"><span></span>Live</span>', $ana);
        $this->assertStringContainsString('Last seen: ' . date('Y-m-d H:i:s', $now - 5), self::text($ana));
        $this->assertStringContainsString('Now: Level 1 - Blockcraft (Default) on blockcraft.example', self::text($ana));
        $this->assertStringContainsString('Client error: Ana broke', self::text($ana));
        $this->assertStringContainsString('name="dismissClientError"', $ana);
        $this->assertStringContainsString('<input type="hidden" name="limitId" value="' . $fixture['anaTotal'] . '">', $ana);
        $this->assertStringContainsString('name="quickBlock" value="Block now"', $ana);
        $this->assertStringContainsString('<option value="now">For now</option>', $ana);
        $this->assertMatchesRegularExpression('~<input type="hidden" name="overrideDate" value="\d{4}-\d{2}-\d{2}">~', $ana);
        $this->assertStringContainsString('name="unlockOverride" value="Allow today"', $ana);
        $this->assertStringContainsString('href="/children/ana"', $ana);
        $this->assertStringContainsString('Open ana\'s page', self::text($ana));
        $this->assertStringContainsString('<li class="budget-status locked">', $ana);
        $this->assertStringContainsString('Games locked', self::text($ana));
        $this->assertMatchesRegularExpression('~Total \d+ min left~', self::text($ana));

        $this->assertStringContainsString('<h4>ben</h4>', $ben);
        $this->assertStringContainsString('<span class="child-status-pill offline"><span></span>Offline</span>', $ben);
        $this->assertStringContainsString('Last seen: ' . date('Y-m-d H:i:s', $now - 1140), self::text($ben));
        $this->assertStringNotContainsString('Now:', self::text($ben));
        $this->assertStringNotContainsString('dismissClientError', $ben);
        $this->assertStringContainsString('<input type="hidden" name="limitId" value="' . $fixture['benTotal'] . '">', $ben);
        $this->assertStringContainsString('href="/children/ben"', $ben);
    }

    public function testTheRecentTitlesTheUnsortedAppsAndTheSitesAreListedPerChild(): void
    {
        $fixture = $this->richConsole();
        $noon = $fixture['noon'];
        $now = $fixture['now'];

        $html = $this->page('/');
        $feed = $this->between($html, '<div class="activity-feed scroll-box" id="recent-feed">', '<h3>Apps not sorted yet</h3>');
        $feedText = self::text($feed);

        // Per child, newest first: ana's four windows, then ben's three.
        $titles = ['Level 1 - Blockcraft', 'Cats - Browser', 'Notes - Editor', 'Level 7 - Minecraft', 'Video - Tube', 'Mail - Inbox', 'Chat - Room'];
        $last = -1;
        foreach ($titles as $title) {
            $position = strpos($feedText, $title);
            $this->assertNotFalse($position, $title);
            $this->assertGreaterThan($last, $position, $title);
            $last = $position;
        }
        $this->assertSame(7, substr_count($feed, 'class="activity-feed-item"'));
        $this->assertStringContainsString('<strong class="feed-time">' . $noon->setTimestamp($now - 780)->format('H:i') . '</strong>', $feed);
        $this->assertStringContainsString('ana used Level 1 - Blockcraft on blockcraft.example Everything else 13 min', $feedText);
        $this->assertStringContainsString('ana used Level 7 - Minecraft on minecraft.example Games 62 min', $feedText);
        $this->assertStringContainsString('<span class="activity-device" title="PC">Study PC</span>', $feed);
        $this->assertStringContainsString('id="sort-1" popover', $feed);
        $this->assertStringContainsString('name="addRuleFromTitle" value="Create rule"', $feed);
        $this->assertStringContainsString('name="addMapping" value="Assign"', $feed);
        $this->assertStringContainsString('name="blockTitle" value="Block this window for ana"', $feed);
        $this->assertStringContainsString('<select id="feed-rows" class="row-limit" data-items="#recent-feed .activity-feed-item">', $html);

        $apps = self::text($this->between($html, '<h3>Apps not sorted yet</h3>', '<h3>Sites today</h3>'));
        $this->assertStringContainsString('Child App Windows Program PC Time Last seen', $apps);
        // Child, app, windows, program (none known), PC, minutes; per child the biggest first.
        foreach (
            [
                'ana Blockcraft 1 title, e.g. Level 1 - Blockcraft — Study PC 12 min',
                'ana Browser 1 title, e.g. Cats - Browser — — 3 min',
                'ana Editor 1 title, e.g. Notes - Editor — — 1 min',
                'ben Tube 1 title, e.g. Video - Tube — — 2 min',
                'ben Inbox 1 title, e.g. Mail - Inbox — — 2 min',
                'ben Room 1 title, e.g. Chat - Room — — 1 min',
            ] as $row
        ) {
            $this->assertStringContainsString($row, $apps);
        }
        $this->assertStringNotContainsString('Nothing unsorted in the last 24 hours.', $apps);

        $sites = $this->between($html, '<h3>Sites today</h3>', '<div class="workspace-panel compact-panel" id="config"');
        $siteText = self::text($sites);
        // Child, site, program, PC, minutes today, last seen: newest first.
        $this->assertStringContainsString('ana blockcraft.example — Study PC 12 min ' . date('H:i', $now - 5), $siteText);
        $this->assertStringContainsString('ana video.example — — 3 min ' . date('H:i', $now - 800), $siteText);
        $this->assertStringContainsString('ana minecraft.example — — 62 min ' . date('H:i', $now - 5280), $siteText);
        $this->assertStringContainsString('<code>blockcraft.example</code>', $sites);
        $this->assertStringContainsString('<input type="hidden" name="rulePattern" value="blockcraft.example">', $sites);
        $this->assertStringContainsString('name="addAccessRule" value="Block"', $sites);
    }

    public function testAFreshInstallShowsTheEmptyStatesOfTheDashboard(): void
    {
        $this->freezeAtNoon();

        $text = self::text($this->page('/'));

        $this->assertStringContainsString('No activity received yet. Make sure a child PC is running the Wasted client.', $text);
        $this->assertStringContainsString('Nothing unsorted in the last 24 hours.', $text);
        $this->assertStringContainsString('No site data yet.', $text);
        $this->assertStringContainsString('No children added yet.', $text);
    }

    public function testTheActivitiesTabHasASwitchForEveryLimitOfEveryChildCountedOrNot(): void
    {
        $fixture = $this->richConsole();
        $limitIds = [$fixture['anaTotal'], $fixture['games'], $fixture['benTotal'], $fixture['play']];
        $configured = $this->service(ConfigRepositoryInterface::class)->findAllLimitConfigsForUsers(['ana', 'ben']);
        $this->assertCount(count($limitIds), array_merge(array_keys($configured['ana']), array_keys($configured['ben'])), 'no other limits');
        $classes = $this->service(ClassRepositoryInterface::class)->findAll();
        $this->assertCount(3, $classes, 'Everything else, Games, Video');
        $mappings = $this->service(ClassLimitMappingRepositoryInterface::class);
        $counted = 0;
        foreach ($classes as $class) {
            $counted += count(array_intersect(array_map('intval', $mappings->findLimitIdsByClass($class->id)), $limitIds));
        }

        $html = $this->page('/');
        $panel = $this->between($html, '<div class="workspace-panel" id="rules" hidden>', '<div class="workspace-panel" id="advanced" hidden>');

        $this->assertSame(count($classes) * count($limitIds), substr_count($panel, 'role="switch"'), 'every limit has a switch on every activity');
        $this->assertSame($counted, substr_count($panel, 'name="removeMapping" value="1" role="switch"') + substr_count($panel, 'aria-disabled="true"'), 'the counted ones are on');
        $this->assertSame(
            count($classes) * count($limitIds) - $counted,
            substr_count($panel, 'name="addMapping" value="1" role="switch"'),
            'and the others are off'
        );
        $this->assertSame(count($classes), substr_count($panel, '>ana &middot; Games</span>'));
        $this->assertSame(count($classes), substr_count($panel, '>ben &middot; Play</span>'));
        $this->assertSame(count($classes), substr_count($panel, '>ben &middot; Total</span>'));
        $games = $this->between($panel, '<h4>Games</h4>', '</article>');
        $this->assertMatchesRegularExpression('~name="removeMapping" value="1" role="switch"\s+aria-checked="true"[^>]*>\s*<span class="switch-track" aria-hidden="true"><span class="switch-knob"></span></span>\s*<span class="switch-text">ana &middot; Games</span>~', $games);
        $this->assertMatchesRegularExpression('~name="addMapping" value="1" role="switch"\s+aria-checked="false"[^>]*>\s*<span class="switch-track" aria-hidden="true"><span class="switch-knob"></span></span>\s*<span class="switch-text">ben &middot; Play</span>~', $games);
        // The own limit of the activity: ana's Games, 10 minutes; Video has none.
        $this->assertStringContainsString('<input type="number" name="minutes" min="0" value="10" aria-label="Daily minutes of ana for Games">', $games);
        $this->assertStringContainsString('aria-label="Daily minutes of ben for Games"', $games);
        $this->assertStringContainsString('<input type="number" name="minutes" min="0" value="" aria-label="Daily minutes of ana for Video">', $panel);
        $this->assertStringContainsString('<h4>Everything else</h4>', $panel);
        $this->assertStringContainsString('<div id="activity-' . $fixture['gamesClass'] . '" popover class="sort-popover activity-popover">', $panel);
        $this->assertStringContainsString('id="builder-' . $fixture['videoClass'] . '"', $panel);
    }

    /** The part of the page between two markers. */
    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, $from);
        $end = strpos($html, $to, $start + strlen($from));
        $this->assertNotFalse($end, $to);
        return substr($html, $start, $end - $start);
    }

    /** @return list<string> the text of each list item */
    private function listItems(string $html): array
    {
        preg_match_all('~<li\b.*?</li>~s', $html, $matches);
        return array_map(self::text(...), $matches[0]);
    }
}
