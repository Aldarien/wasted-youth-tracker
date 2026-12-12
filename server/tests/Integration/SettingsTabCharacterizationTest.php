<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;

/**
 * The settings tab of GET /, the retention policy and the read-only client settings as they are today, pinned before
 * they move onto the parent API: what a reader sees, the form field names, ids and values, which option is selected,
 * escaping and the empty states. Two children exist throughout: the lists of the tab are those of everyone only.
 */
final class SettingsTabCharacterizationTest extends PageTestCase
{
    public function testAFreshInstallShowsEveryFieldEmptyWithItsDefaultAsPlaceholder(): void
    {
        $this->freezeAtNoon();
        $this->addChild('ana');
        $this->addChild('ben');

        $html = $this->page('/');
        $tab = $this->between($html, 'id="config" hidden>', 'id="users" hidden>');

        $rows = [
            'sample_interval_seconds' => [5, 15], 'warn_seconds' => [0, 300], 'grace_period_seconds' => [0, 30],
            'kill_after_seconds' => [0, 10], 'offline_grace_period_seconds' => [0, 60], 'unassigned_daily_minutes' => [0, 30],
        ];
        foreach ($rows as $key => [$min, $default]) {
            $this->assertMatchesRegularExpression(
                '~id="setting-' . $key . '" type="number" name="configValue" min="' . $min . '" required\s+value="" placeholder="' . $default . '"~',
                $tab,
                $key
            );
        }
        $this->assertSame(8, substr_count($tab, 'name="setGlobalConfig" value="1"'), 'six setting rows and the two save buttons of the end-of-time actions');
        $this->assertSame(0, substr_count($tab, 'value="Use default"'));
        $this->assertStringContainsString('Other settings (2)', self::text($tab), 'what adding a child stores');
        $this->assertStringContainsString('total_limit_minutes_day 0 total_limit_name Total', self::text($tab));

        // One access scope on the page, the one of everyone, with nothing on it and nothing selected.
        $this->assertSame(1, substr_count($html, 'class="access-scope"'));
        $this->assertStringContainsString('<h3 id="access-everyone">Everyone</h3>', $tab);
        $this->assertSame(['Off', 'Off'], $this->switchValues($tab));
        $this->assertStringContainsString('name="setGlobalConfig" value="Turn on"', $tab);
        $this->assertStringNotContainsString('value="Turn off"', $tab);
        $this->assertStringNotContainsString(' selected>', $tab);
        $this->assertStringContainsString('Nothing listed yet.', $tab);
        $this->assertStringNotContainsString('name="ruleKey"', $tab);
        $this->assertStringContainsString('<input type="hidden" name="accessScope" value="">', $tab);
        $this->assertSame(['block', 'allow', 'except', '15', '30', '60', '120', '480', 'site', 'app'], $this->optionValues($this->between($tab, 'class="form-inline access-add"', '</form>')));
    }

    public function testAFreshInstallShowsNoRetentionAndTheBuiltInClientSettings(): void
    {
        $now = $this->freezeAtNoon();
        $this->addChild('ana');

        $advanced = $this->advanced($this->page('/'));
        $text = self::text($advanced);

        $this->assertMatchesRegularExpression('~name="retentionDays" min="1" max="3650" placeholder="forever"\s+value=""~', $advanced);
        $this->assertStringContainsString('Current retention: keep forever', $text);
        $this->assertStringNotContainsString('Next prune would delete', $text);
        $this->assertStringContainsString('Last prune: never run.', $text);
        $this->assertStringContainsString('<input type="date" name="datePrune" value="' . $now->format('Y-m-d') . '">', $advanced);

        $this->assertStringContainsString(
            'sample_interval_seconds 15 grace_period_seconds 30 kill_after_seconds 10 offline_grace_period_seconds 60 warn_seconds 300 '
            . 'unassigned_daily_minutes 30 (daily allowance for Windows accounts you have not assigned yet) '
            . 'ignore_processes explorer.exe, AutoHotkey.exe, Wasted Youth Tracker.exe, LogiOverlay.exe watch_processes none',
            $text
        );
    }

    public function testStoredSettingsFillTheFieldsAndTheRestIsListedInKeyOrderEscaped(): void
    {
        $this->freezeAtNoon();
        $this->addChild('ana');
        $this->addChild('ben');
        $config = $this->service(ConfigRepositoryInterface::class);
        $config->setGlobalConfig('warn_seconds', '240');
        $config->setGlobalConfig('unassigned_daily_minutes', '45');
        $config->setGlobalConfig('theme', 'dark');
        $config->setGlobalConfig('a<b>', 'x&"y');
        $config->setGlobalConfig('ignore_process_2', 'calc.exe');
        $config->setGlobalConfig('ignore_process_1', 'notepad.exe');
        $config->setGlobalConfig('watch_process_1', 'chrome.exe=Chrome');
        $config->setGlobalConfig('watch_process_2', 'a=b=Title');

        $html = $this->page('/');
        $tab = $this->between($html, 'id="config" hidden>', 'id="users" hidden>');

        $this->assertMatchesRegularExpression('~id="setting-warn_seconds" type="number" name="configValue" min="0" required\s+value="240" placeholder="300"~', $tab);
        $this->assertMatchesRegularExpression('~id="setting-unassigned_daily_minutes" type="number" name="configValue" min="0" required\s+value="45" placeholder="30"~', $tab);
        $this->assertMatchesRegularExpression('~id="setting-sample_interval_seconds" type="number" name="configValue" min="5" required\s+value="" placeholder="15"~', $tab);
        $this->assertSame(2, substr_count($tab, 'name="clearGlobalConfig" value="Use default"'));
        $this->assertStringContainsString('Other settings (8)', self::text($tab));
        preg_match_all('~<td><code>(.*?)</code></td>~', $tab, $keys);
        $this->assertSame(['a&lt;b&gt;', 'ignore_process_1', 'ignore_process_2', 'theme', 'total_limit_minutes_day', 'total_limit_name', 'watch_process_1', 'watch_process_2'], $keys[1]);
        $this->assertStringContainsString('<td>x&amp;&quot;y</td>', $tab);
        $this->assertStringContainsString('<td>dark</td>', $tab);

        // The client settings repeat the same keys as the PC gets them.
        $text = self::text($this->advanced($html));
        $this->assertStringContainsString(
            'warn_seconds 240 unassigned_daily_minutes 45 (daily allowance for Windows accounts you have not assigned yet) '
            . 'ignore_processes notepad.exe, calc.exe watch_processes chrome.exe = Chrome, a=b = Title',
            $text
        );
    }

    public function testTheListsOfEveryoneShowTheirEntriesAndTheSwitchesTheirState(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $this->addChild('ana');
        $this->addChild('ben');
        foreach ([['block', 'site', 'youtube.com'], ['block', 'site', 'a.example'], ['allow', 'app', 'spotify.exe']] as [$mode, $kind, $pattern]) {
            $this->assertSame(303, $this->post(['addAccessRule' => '1', 'accessScope' => '', 'ruleMode' => $mode, 'ruleKind' => $kind, 'rulePattern' => $pattern]));
        }
        $this->assertSame(303, $this->post(['addAccessRule' => '1', 'accessScope' => '', 'ruleMode' => 'except', 'ruleMinutes' => '30', 'ruleKind' => 'site', 'rulePattern' => 'khanacademy.org']));
        $this->assertSame(303, $this->post(['addAccessRule' => '1', 'accessScope' => 'ana', 'ruleMode' => 'block', 'ruleKind' => 'site', 'rulePattern' => 'anas.example']));
        $config = $this->service(ConfigRepositoryInterface::class);
        $config->setGlobalConfig('only_allowed_sites', 'true');
        $config->setGlobalConfig('time_up_action', 'lock');
        $config->setGlobalConfig('return_action', 'shutdown');

        $html = $this->page('/');
        $tab = $this->between($html, 'id="config" hidden>', 'id="users" hidden>');
        preg_match_all('~<tr>\s*<td>(.*?)</td>\s*<td>(.*?)</td>~s', $this->between($tab, 'class="access-scope"', '</section>'), $rows);
        $this->assertSame(
            [
                'Blocked site|a.example', 'Blocked site|youtube.com', 'Always allowed program|spotify.exe',
                'Allowed for now: site|khanacademy.org until ' . date('H:i', $now + 1800),
            ],
            array_map(static fn (string $label, string $entry): string => $label . '|' . self::text($entry), $rows[1], $rows[2])
        );
        $this->assertStringNotContainsString('anas.example', $tab, 'ana\'s own entry is on her page');
        $this->assertSame(4, substr_count($tab, 'name="removeAccessRule"'));
        $this->assertSame(5, substr_count($tab, '<input type="hidden" name="accessScope" value="">'), 'four entries and the add form');
        $this->assertMatchesRegularExpression('~name="ruleKey" value="block_site_[0-9a-f]{8}"~', $tab);

        $this->assertSame(['On', 'Off'], $this->switchValues($tab));
        $this->assertStringContainsString('name="clearGlobalConfig" value="Turn off"', $tab);
        $this->assertStringContainsString('name="setGlobalConfig" value="Turn on"', $tab);
        $this->assertStringContainsString('<option value="lock" selected>lock the PC</option>', $tab);
        $this->assertStringContainsString('<option value="shutdown" selected>shut the PC down</option>', $tab);
        $this->assertSame(2, substr_count($tab, ' selected>'));
        $this->assertStringContainsString('Other settings (2)', self::text($tab), 'the lists and their switches are not listed again');
    }

    public function testRetentionAndTheLastPruneAreShownWithTheirDates(): void
    {
        $noon = $this->freezeAtNoon();
        $this->addChild('ana');
        $retention = $this->service(RetentionServiceInterface::class);
        $retention->setRetentionDays(30);
        $cutoff = $noon->modify('-45 days');
        $retention->recordPrune($cutoff);

        $advanced = $this->advanced($this->page('/'));
        $text = self::text($advanced);

        $this->assertMatchesRegularExpression('~name="retentionDays" min="1" max="3650" placeholder="forever"\s+value="30"~', $advanced);
        $this->assertStringContainsString('Current retention: 30 days', $text);
        $this->assertStringContainsString('Next prune would delete data older than ' . $noon->modify('-30 days')->format('Y-m-d H:i') . '.', $text);
        $this->assertStringContainsString('Last prune: ' . $noon->format('Y-m-d H:i') . ', removed data older than ' . $cutoff->format('Y-m-d') . '.', $text);
        $this->assertStringNotContainsString('Last prune: never run.', $text);
        $this->assertStringContainsString('<input type="date" name="datePrune" value="' . $noon->format('Y-m-d') . '">', $advanced);
    }

    public function testTheUnassignedCardNamesTheDailyAllowanceOfTheSettings(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $this->addChild('ana');
        $device = (int) $this->service(DeviceRepositoryInterface::class)->add(new Device(null, 'Den PC', null, null, 1))->id;
        $this->service(DeviceAccountRepositoryInterface::class)->recordSighting($device, 'S-1-5-21-7', 'guest', $now);
        $config = $this->service(ConfigRepositoryInterface::class);

        $this->assertStringContainsString('allowance (30 min) and nothing is recorded', self::text($this->page('/')));

        $config->setGlobalConfig('unassigned_daily_minutes', '45');
        $this->assertStringContainsString('allowance (45 min) and nothing is recorded', self::text($this->page('/')));

        $config->setGlobalConfig('unassigned_daily_minutes', '0');
        $this->assertStringContainsString('allowance (0 min) and nothing is recorded', self::text($this->page('/')));

        $config->setGlobalConfig('unassigned_daily_minutes', 'abc');
        $this->assertStringContainsString('allowance (30 min) and nothing is recorded', self::text($this->page('/')), 'a bad value falls back to the default');
    }

    /** @param array<string, string> $form */
    private function post(array $form): int
    {
        return $this->request($this->app, 'POST', '/', $form)->getStatusCode();
    }

    private function advanced(string $html): string
    {
        return $this->between($html, 'id="advanced" hidden>', '<p class="page-note">');
    }

    /** @return list<string> */
    private function switchValues(string $html): array
    {
        preg_match_all('~<strong class="switch-value">(On|Off)</strong>~', $html, $matches);
        return $matches[1];
    }

    /** @return list<string> the value of every option */
    private function optionValues(string $html): array
    {
        preg_match_all('~<option value="([^"]*)"~', $html, $matches);
        return $matches[1];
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
