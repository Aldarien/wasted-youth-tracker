<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\ConsoleBlocksPresenter;

/** The settings tab, retention and client settings of the console from the answer of ParentApi::settings(): the keyed shapes the templates read. */
final class ConsoleSettingsBlocksTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function answer(array $override = []): array
    {
        return $override + [
            'global' => [['key' => 'theme', 'value' => 'dark'], ['key' => '12', 'value' => 'x']],
            'access' => [
                'lists' => ['block_site' => [['key' => 'block_site_ab', 'pattern' => 'a.example', 'until' => null]], 'allow_site' => []],
                'only_allowed_sites' => true, 'only_allowed_apps' => false, 'time_up' => 'lock', 'on_return' => '',
            ],
            'unassigned_daily_minutes' => 45,
            'retention' => ['days' => 30, 'next_cutoff' => 1000000, 'last_run_at' => 1500000, 'last_cutoff' => 1200000],
            'client' => [
                'settings' => [['key' => 'warn_seconds', 'value' => 240], ['key' => 'sample_interval_seconds', 'value' => 15]],
                'ignore_processes' => ['notepad.exe'],
                'watch_processes' => [['process' => 'chrome.exe', 'title' => 'Chrome']],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function blocks(array $override = []): array
    {
        return (new ConsoleBlocksPresenter())->settings(self::answer($override), new DateTimeZone('America/Santiago'));
    }

    public function testTheGlobalSettingsAreKeyedAgainAndTheScopeIsThatOfEveryone(): void
    {
        $blocks = self::blocks();

        $this->assertSame(['theme' => 'dark', 12 => 'x'], $blocks['globalConfig']);
        $this->assertSame([[
            'id' => '', 'label' => 'Everyone',
            'lists' => ['block_site' => [['key' => 'block_site_ab', 'pattern' => 'a.example', 'until' => null]], 'allow_site' => []],
            'only_allowed_sites' => true, 'only_allowed_apps' => false, 'time_up' => 'lock', 'on_return' => '',
        ]], $blocks['accessScopes']);
        $this->assertSame(45, $blocks['unassignedDailyMinutes']);
    }

    public function testTheClientSettingsAreKeyedAgainInTheOrderGiven(): void
    {
        $client = self::blocks()['clientSettings'];

        $this->assertSame(['warn_seconds' => 240, 'sample_interval_seconds' => 15], $client['settings']);
        $this->assertSame(['notepad.exe'], $client['ignore_processes']);
        $this->assertSame([['process' => 'chrome.exe', 'title' => 'Chrome']], $client['watch_processes']);
    }

    public function testTheRetentionTimesAreDatesInTheZoneOfTheClock(): void
    {
        $retention = self::blocks()['retention'];

        $this->assertSame(30, $retention['days']);
        $this->assertInstanceOf(DateTimeImmutable::class, $retention['nextCutoff']);
        $this->assertSame(1000000, $retention['nextCutoff']->getTimestamp());
        $this->assertSame('America/Santiago', $retention['nextCutoff']->getTimezone()->getName());
        $this->assertSame(1500000, $retention['lastRunAt']->getTimestamp());
        $this->assertSame(1200000, $retention['lastCutoff']->getTimestamp());
    }

    public function testNoPolicyAndNoPruneStayNull(): void
    {
        $retention = self::blocks(['retention' => ['days' => null, 'next_cutoff' => null, 'last_run_at' => null, 'last_cutoff' => null]])['retention'];

        $this->assertSame(['days' => null, 'nextCutoff' => null, 'lastRunAt' => null, 'lastCutoff' => null], $retention);
    }
}
