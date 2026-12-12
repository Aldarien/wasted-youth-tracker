<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/**
 * GET /children/{id} as it is today, pinned before the page moves onto the parent API: the 404, every tab and the
 * pages of the history. The figures follow from PageTestCase::richConsole(); ChildHistoryUiTest pins the 90 days.
 */
final class ChildPageCharacterizationTest extends PageTestCase
{
    public function testAnUnknownChildIsAPlainTextNotFoundAndIdsAreCaseSensitive(): void
    {
        $this->richConsole();

        foreach (['/children/nobody', '/children/ANA', '/children/an', '/children/ana%20'] as $path) {
            $response = $this->request($this->app, 'GET', $path);
            $this->assertSame(404, $response->getStatusCode(), $path);
            $this->assertSame('No such child.', (string) $response->getBody(), $path);
            $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'), $path);
        }
        $this->assertSame(200, $this->request($this->app, 'GET', '/children/ana')->getStatusCode());
    }

    public function testEveryTabOfTheChildPageShowsThatChildAndOnlyThatChild(): void
    {
        $fixture = $this->richConsole();
        $noon = $fixture['noon'];
        $now = $fixture['now'];
        $config = $this->service(ConfigRepositoryInterface::class);
        $config->setUserConfig('ana', AccessRule::keyFor('block', 'site', 'youtube.com'), 'youtube.com');
        $config->setUserConfig('ana', 'only_allowed_apps', '1');
        $config->setUserConfig('ana', 'time_up_action', 'lock');
        $config->setUserConfig('ben', AccessRule::keyFor('block', 'site', 'ben.example'), 'ben.example');

        $html = $this->page('/children/ana');
        $text = self::text($html);

        $this->assertStringContainsString('<title>Wasted Youth Tracker - ana</title>', $html);
        $this->assertStringContainsString('/assets/js/index.js?v=', $html);
        $this->assertStringContainsString('id="alerts-live"', $html);
        foreach (['now', 'history', 'limits', 'rules', 'accounts', 'technical'] as $tab) {
            $this->assertStringContainsString('id="tab-' . $tab . '" type="button" role="tab" aria-controls="' . $tab . '"', $html);
            $this->assertStringContainsString('data-tab="' . $tab . '"', $html);
        }
        $this->assertStringNotContainsString('ben', $this->between($html, '<section class="workspace-panel" id="now">', '<section class="workspace-panel" id="history" hidden>'));

        // Right now.
        $this->assertStringContainsString('Right now Live · last seen ' . date('Y-m-d H:i:s', $now - 5), $text);
        $this->assertStringContainsString('Now: Level 1 - Blockcraft (Default) on blockcraft.example', $text);
        $this->assertStringContainsString('Client error: Ana broke', $text);
        $this->assertSame(1, substr_count($html, 'name="dismissClientError"'));
        $this->assertStringContainsString('<li class="budget-status locked">', $html);
        $this->assertMatchesRegularExpression('~Total \d+ min left~', $text);
        $this->assertStringContainsString('Games locked', $text);
        $this->assertStringContainsString('<input type="hidden" name="limitId" value="' . $fixture['anaTotal'] . '">', $html);
        $this->assertStringContainsString('name="quickBlock" value="Block now"', $html);
        $this->assertStringContainsString('name="unlockOverride" value="Allow today"', $html);

        // History: newest first, grouped by day, with the PC.
        $history = $this->between($html, '<section class="workspace-panel" id="history" hidden>', '<section class="workspace-panel" id="limits" hidden>');
        $historyText = self::text($history);
        $this->assertStringContainsString($noon->format('l, j F Y'), $historyText);
        $this->assertSame(4, substr_count($history, 'class="feed-row history-row"'));
        $this->assertSame(1, substr_count($history, '<h4 class="history-day">'));
        $this->assertStringContainsString('<strong class="feed-time">' . $noon->setTimestamp($now - 780)->format('H:i') . '</strong>', $history);
        $this->assertStringContainsString('Level 1 - Blockcraft on blockcraft.example Everything else 13 min Study PC', $historyText);
        $this->assertStringContainsString('Level 7 - Minecraft on minecraft.example Games 62 min', $historyText);
        $this->assertStringContainsString('Notes - Editor Everything else 2 min', $historyText);
        $positions = array_map(static fn (string $title): int|false => strpos($historyText, $title), ['Blockcraft', 'Cats - Browser', 'Notes - Editor', 'Minecraft']);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'newest first');
        $this->assertStringNotContainsString('Video - Tube', $historyText, 'ben\'s windows are his');
        $this->assertStringNotContainsString('Older', $historyText);
        $this->assertStringNotContainsString('Newer', $historyText);

        // Time limits: ana's own, the Total first.
        $limits = $this->between($html, '<section class="workspace-panel" id="limits" hidden>', '<section class="workspace-panel" id="rules" hidden>');
        $this->assertStringContainsString('<strong class="budget-name">Total (Total)</strong>', $limits);
        $this->assertStringContainsString('<input type="text" name="limitName" value="Games" required>', $limits);
        $this->assertStringNotContainsString('value="Play"', $limits);
        $this->assertSame(1, substr_count($limits, 'name="renameLimit"'));
        $this->assertSame(1, substr_count($limits, 'name="removeLimit"'), 'the Total cannot be removed');
        $this->assertStringContainsString('<input type="number" name="configValue" min="0" value="120" placeholder="no time">', $limits);
        $this->assertStringContainsString('<input type="number" name="configValue" min="0" value="10" placeholder="no time">', $limits);
        $this->assertStringContainsString('<td><code>locked</code></td>', $limits);
        $this->assertStringContainsString('<input type="hidden" name="limitId" value="' . $fixture['games'] . '">', $limits);
        $this->assertStringContainsString('name="addLimit" value="Add limit"', $limits);
        $this->assertStringContainsString('name="clearOverrides"', $limits);

        // Blocked and allowed: ana's list, not ben's and not the list of everyone.
        $rules = $this->between($html, '<section class="workspace-panel" id="rules" hidden>', '<section class="workspace-panel" id="accounts" hidden>');
        $rulesText = self::text($rules);
        $this->assertStringContainsString('<h3 id="access-ana">ana</h3>', $rules);
        $this->assertStringContainsString('Blocked site youtube.com', $rulesText);
        $this->assertStringNotContainsString('ben.example', $rules);
        $this->assertMatchesRegularExpression('~Only allow programs on the allowed list.*?<strong class="switch-value">On</strong>\s*<input type="submit" name="clearUserConfig" value="Turn off"~s', $rules);
        $this->assertMatchesRegularExpression('~Only allow sites on the allowed list.*?<strong class="switch-value">Off</strong>\s*<input type="submit" name="setUserConfig" value="Turn on"~s', $rules);
        $this->assertStringContainsString('<option value="lock" selected>lock the PC</option>', $rules);
        $this->assertStringContainsString('<input type="hidden" name="selectedUser" value="ana">', $rules);
        $this->assertStringContainsString('name="addAccessRule" value="Add"', $rules);
        $this->assertStringContainsString('The lists for everyone apply as well.', $rulesText);

        // Windows accounts: hers, not ben's and not the one nobody decided on.
        $accounts = self::text($this->between($html, '<section class="workspace-panel" id="accounts" hidden>', '<section class="workspace-panel" id="technical" hidden>'));
        $this->assertStringContainsString('Windows account PC Last seen ana-pc Study PC ' . date('Y-m-d H:i', $now), $accounts);
        $this->assertStringNotContainsString('guest', $accounts);

        // Technical settings.
        $technical = $this->between($html, '<section class="workspace-panel" id="technical" hidden>', '</main>');
        $this->assertStringContainsString('<input id="childName" type="text" name="newName" maxlength="32" required value="ana">', $technical);
        $this->assertStringContainsString('name="renameUser"', $technical);
        $this->assertStringContainsString('name="removeUser" value="Remove ana"', $technical);
        $this->assertStringContainsString('Settings of ana\'s PCs', self::text($technical));
    }

    public function testTheHistoryComesInPagesOfOneHundredAndAnyPageNumberIsRead(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $this->addChild('kid');
        $empty = self::text($this->page('/children/kid'));
        $activity = new PdoActivityRepository($this->connection);
        for ($i = 1; $i <= 105; $i++) {
            $from = $now - 3 * 86400 - $i * 60;
            $activity->save(new ActivityRecord('kid', $i, $from, $from + 30, 1, "Window $i"));
        }
        $rows = static fn (string $html): int => substr_count($html, 'class="feed-row history-row"');

        $first = $this->page('/children/kid');
        $second = $this->page('/children/kid?history=2');
        $beyond = $this->page('/children/kid?history=3');

        $this->assertStringContainsString('No activity in the last 90 days.', $empty);
        $this->assertSame(100, $rows($first));
        $this->assertStringContainsString('Window 1<', $first, 'the newest');
        $this->assertStringNotContainsString('Window 101<', $first);
        $this->assertStringContainsString('<a href="?history=2#history">Older &rarr;</a>', $first);
        $this->assertStringNotContainsString('Newer', $first);
        $this->assertSame(5, $rows($second));
        $this->assertStringContainsString('Window 101<', $second);
        $this->assertStringContainsString('<a href="?history=1#history">&larr; Newer</a>', $second);
        $this->assertStringNotContainsString('Older', $second);
        $this->assertSame(0, $rows($beyond));
        $this->assertStringContainsString('Nothing older.', $beyond);

        // The page casts the number to an int and then keeps it between 1 and 100000.
        foreach (['?history=abc', '?history=0', '?history=-4', '?history=', '?history[]=2'] as $query) {
            $this->assertSame(100, $rows($this->page('/children/kid' . $query)), $query);
        }
        $this->assertStringContainsString('Nothing older.', $this->page('/children/kid?history=9999999'));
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
}
