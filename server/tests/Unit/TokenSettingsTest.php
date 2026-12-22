<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\TokenSettings;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;

class TokenSettingsTest extends TestCase
{
    private TokenSettings $settings;

    protected function setUp(): void
    {
        $this->settings = new TokenSettings(new SlotParser(new FrozenClock(new DateTimeImmutable('2026-09-11 12:00:00'))));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function validValues(): iterable
    {
        foreach (['user', 'global'] as $scope) {
            yield "$scope sample" => [$scope, 'sample_interval_seconds', '5'];
            foreach (['warn_seconds', 'grace_period_seconds', 'kill_after_seconds', 'offline_grace_period_seconds'] as $key) {
                yield "$scope $key" => [$scope, $key, '0'];
                yield "$scope $key big" => [$scope, $key, '600'];
            }
            yield "$scope sites" => [$scope, 'only_allowed_sites', 'true'];
            yield "$scope apps" => [$scope, 'only_allowed_apps', 'true'];
            foreach (['none', 'lock', 'logoff'] as $action) {
                yield "$scope time_up $action" => [$scope, 'time_up_action', $action];
            }
            foreach (['none', 'lock', 'logoff', 'shutdown'] as $action) {
                yield "$scope return $action" => [$scope, 'return_action', $action];
            }
        }
        yield 'global unassigned' => ['global', 'unassigned_daily_minutes', '0'];
        yield 'limit minutes' => ['limit', 'minutes_day', '90'];
        yield 'limit times' => ['limit', 'times', '08:00-12:30, 14:00-18:00'];
    }

    #[DataProvider('validValues')]
    public function testValidValuesPass(string $scope, string $key, string $value): void
    {
        $this->settings->check($scope, $key, $value);

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function badValues(): iterable
    {
        yield 'negative warn' => ['user', 'warn_seconds', '-1'];
        yield 'sample too low' => ['global', 'sample_interval_seconds', '4'];
        yield 'time up reboot' => ['user', 'time_up_action', 'reboot'];
        yield 'time up shutdown' => ['user', 'time_up_action', 'shutdown'];
        yield 'return reboot' => ['global', 'return_action', 'reboot'];
        yield 'sites false' => ['user', 'only_allowed_sites', 'false'];
        yield 'apps 1' => ['global', 'only_allowed_apps', '1'];
        yield 'exponent' => ['user', 'warn_seconds', '1e3'];
        yield 'leading space' => ['user', 'warn_seconds', ' 5'];
        yield 'plus' => ['user', 'warn_seconds', '+5'];
        yield 'decimal' => ['user', 'warn_seconds', '5.5'];
        yield 'empty' => ['user', 'warn_seconds', ''];
        yield 'huge' => ['user', 'warn_seconds', '99999999999999999999'];
        yield 'unassigned negative' => ['global', 'unassigned_daily_minutes', '-3'];
        yield 'minutes words' => ['limit', 'minutes_day', 'lots'];
        yield 'bad times' => ['limit', 'times', 'whenever'];
    }

    #[DataProvider('badValues')]
    public function testBadValuesAreInvalidArgumentsNamingTheKey(string $scope, string $key, string $value): void
    {
        try {
            $this->settings->check($scope, $key, $value);
            $this->fail("$key=$value passed");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($key, $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function maximums(): iterable
    {
        foreach (['user', 'global'] as $scope) {
            yield "$scope sample" => [$scope, 'sample_interval_seconds', 300];
            yield "$scope warn" => [$scope, 'warn_seconds', 3600];
            yield "$scope grace" => [$scope, 'grace_period_seconds', 3600];
            yield "$scope kill" => [$scope, 'kill_after_seconds', 600];
            yield "$scope offline" => [$scope, 'offline_grace_period_seconds', 3600];
        }
        yield 'global unassigned' => ['global', 'unassigned_daily_minutes', 1440];
        yield 'limit minutes' => ['limit', 'minutes_day', 1440];
    }

    #[DataProvider('maximums')]
    public function testTheMaximumPassesAndOneAboveIsRefusedNamingTheKey(string $scope, string $key, int $max): void
    {
        $this->settings->check($scope, $key, (string) $max);

        try {
            $this->settings->check($scope, $key, (string) ($max + 1));
            $this->fail("$key=" . ($max + 1) . ' passed');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($key, $e->getMessage());
            $this->assertStringContainsString((string) $max, $e->getMessage());
        }
    }

    public function testLeadingZerosAreAWholeNumber(): void
    {
        $this->settings->check('user', 'warn_seconds', '05');

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forbiddenKeys(): iterable
    {
        foreach (['user', 'global', 'limit'] as $scope) {
            foreach (
                [
                    'retention.days', 'Retention.Days', 'RETENTION.LAST_RUN_AT', 'retention.last_run_at', 'theme',
                    'block_site_deadbeef', 'Allow_App_x', 'EXCEPT_SITE_1', 'unknown', '', 'Warn_Seconds', 'times_mon',
                ] as $key
            ) {
                yield "$scope $key" => [$scope, $key];
            }
        }
        yield 'user unassigned' => ['user', 'unassigned_daily_minutes'];
        yield 'limit warn' => ['limit', 'warn_seconds'];
        yield 'limit sites' => ['limit', 'only_allowed_sites'];
        yield 'user minutes_day' => ['user', 'minutes_day'];
        yield 'global times' => ['global', 'times'];
        yield 'bad scope' => ['device', 'warn_seconds'];
    }

    #[DataProvider('forbiddenKeys')]
    public function testKeysOutsideTheAllowlistAreForbiddenForAnyValueAndForClearing(string $scope, string $key): void
    {
        foreach (['1', 'true', null] as $value) {
            try {
                $this->settings->check($scope, $key, $value);
                $this->fail("$scope $key was allowed");
            } catch (ActionForbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function minuteActions(): iterable
    {
        yield 'activity minutes' => ['setActivityMinutes'];
        yield 'override minutes' => ['setOverrideMinutes'];
    }

    #[DataProvider('minuteActions')]
    public function testAMinuteActionHoldsAtMostADayAndOneAboveIsRefusedNamingTheField(string $action): void
    {
        $this->settings->checkMinutes($action, 0);
        $this->settings->checkMinutes($action, 1440);

        try {
            $this->settings->checkMinutes($action, 1441);
            $this->fail("$action accepted 1441");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('minutes', $e->getMessage());
            $this->assertStringContainsString('1440', $e->getMessage());
        }
    }

    public function testNoMinutesAndAnActionWithoutAMinuteCeilingAreNotChecked(): void
    {
        $this->settings->checkMinutes('setActivityMinutes', null);
        $this->settings->checkMinutes('quickBlock', 99999);

        $this->addToAssertionCount(1);
    }

    public function testClearingAnAllowedKeyNeedsNoValue(): void
    {
        $this->settings->check('user', 'warn_seconds', null);
        $this->settings->check('limit', 'times', null);

        $this->addToAssertionCount(1);
    }
}
