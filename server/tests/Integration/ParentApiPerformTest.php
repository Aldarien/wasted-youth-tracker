<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Api\Action\ActionForbidden;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Api\ParentApi;
use Zieren\WYT\Application\Audit\TokenIdentity;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\ParentTokenService;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\OverrideRepositoryInterface;
use Zieren\WYT\Domain\Security\TokenLevel;

final class ParentApiPerformTest extends ParentApiTestCase
{
    private ParentApi $api;
    private \DateTimeImmutable $noon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->noon = $this->freezeAtNoon();
        $this->api = $this->service(ParentApi::class);
    }

    public function testAReadCallerIsForbiddenBeforeItsInputIsRead(): void
    {
        foreach (['quickBlock', 'unlockOverride', 'clearOverrides', 'approveTimeRequest'] as $name) {
            try {
                $this->api->perform(Caller::token(TokenLevel::Read), $name, ['limitId' => 'not a number', 'duration' => [], 'overrideDate' => 'x']);
                $this->fail("$name ran");
            } catch (ActionForbidden $e) {
                $this->assertSame($name, $e->action);
            }
        }
    }

    public function testADailyCallerBlocksATimeBudgetForNowAndTodayButNotForever(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $daily = Caller::token(TokenLevel::Daily);
        $this->recordTokenIdentity();

        $this->api->perform($daily, 'quickBlock', ['userId' => 'kevin', 'limitId' => $limitId, 'duration' => 'today']);
        $this->api->perform($daily, 'quickBlock', ['userId' => 'kevin', 'limitId' => (string) $limitId, 'duration' => 'now']);
        $this->assertCount(2, $this->connection->query('SELECT id FROM audit_log'));
        try {
            $this->api->perform($daily, 'quickBlock', ['userId' => 'kevin', 'limitId' => $limitId, 'duration' => 'forever']);
            $this->fail('forever ran');
        } catch (ActionForbidden) {
            $this->assertCount(2, $this->connection->query('SELECT id FROM audit_log'));
        }
        $this->api->perform(Caller::token(TokenLevel::Manage), 'quickBlock', ['userId' => 'kevin', 'limitId' => $limitId, 'duration' => 'forever']);
        $this->assertCount(3, $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testForeverAlsoZeroesTodayAndUnlockKeepsTheDailyZero(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $manage = Caller::token(TokenLevel::Manage);
        $today = $this->noon->format('Y-m-d');
        $overrideMinutes = fn (): mixed => $this->connection->query(
            'SELECT minutes FROM overrides WHERE user = %s AND limit_id = %i AND date = %s',
            'kevin',
            $limitId,
            $today,
        )[0]['minutes'];

        $this->service(LimitManagementServiceInterface::class)->setLimitConfig('kevin', $limitId, 'minutes_day', '30');
        $this->api->perform($manage, 'grantMinutes', ['userId' => 'kevin', 'limitId' => $limitId, 'minutes' => 15]);
        $this->assertSame(45, (int) $overrideMinutes()); // 30 daily + 15 granted

        $this->api->perform($manage, 'quickBlock', ['userId' => 'kevin', 'limitId' => $limitId, 'duration' => 'forever']);

        $this->assertSame(0, (int) $overrideMinutes());
        $this->assertSame('0', $this->service(ConfigRepositoryInterface::class)->getLimitConfig($limitId)['minutes_day']);

        $this->api->perform($manage, 'unlockOverride', ['userId' => 'kevin', 'overrideDate' => $today, 'limitId' => $limitId]);
        $this->assertNull($overrideMinutes(), "today's zero is removed");
        $this->assertSame('0',$this->service(ConfigRepositoryInterface::class)->getLimitConfig($limitId)['minutes_day']);
    }

    public function testADailyCallerUnlocksOnlyTodayAndAnImpossibleDateIsRefused(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $daily = Caller::token(TokenLevel::Daily);
        $this->recordTokenIdentity();
        $input = fn (string $date): array => ['userId' => 'kevin', 'overrideDate' => $date, 'limitId' => $limitId];
        $today = $this->noon->format('Y-m-d');

        $this->api->perform($daily, 'unlockOverride', $input($today));
        $this->api->perform($daily, 'clearOverrides', $input($today));
        $this->assertCount(2, $this->connection->query('SELECT id FROM audit_log'));
        foreach (['unlockOverride', 'clearOverrides'] as $name) {
            foreach ([$this->noon->modify('-1 day'), $this->noon->modify('+1 day')] as $other) {
                try {
                    $this->api->perform($daily, $name, $input($other->format('Y-m-d')));
                    $this->fail("$name ran for " . $other->format('Y-m-d'));
                } catch (ActionForbidden) {
                    $this->addToAssertionCount(1);
                }
            }
            try {
                $this->api->perform($daily, $name, $input('2026-02-31'));
                $this->fail("$name accepted an impossible date");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Missing or invalid field: overrideDate', $e->getMessage());
            }
        }
        $this->assertCount(2, $this->connection->query('SELECT id FROM audit_log'));
        $this->api->perform(Caller::token(TokenLevel::Manage), 'unlockOverride', $input($this->noon->modify('-1 day')->format('Y-m-d')));
        $this->assertCount(3, $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testNoTokenRunsRemoveUser(): void
    {
        $this->addChild('kevin');

        $this->expectException(ActionForbidden::class);

        $this->api->perform(Caller::token(TokenLevel::Manage), 'removeUser', ['userId' => 'kevin']);
    }

    public function testADailyCallerDismissesAClientErrorAndTheTokenIsAudited(): void
    {
        $this->addChild('kevin');
        $tokenId = $this->recordTokenIdentity();

        $this->api->perform(Caller::token(TokenLevel::Daily), 'dismissClientError', ['userId' => ' kevin ', 'junk' => 1]);

        $rows = $this->connection->query('SELECT action, subject, token_id FROM audit_log');
        $this->assertCount(1, $rows);
        $this->assertSame('DismissClientErrorCommand', $rows[0]['action']);
        $this->assertSame('kevin', $rows[0]['subject']);
        $this->assertSame($tokenId, (int) $rows[0]['token_id']);
    }

    public function testADailyCallerAcknowledgesAnAlert(): void
    {
        $tokenId = $this->recordTokenIdentity();

        $this->api->perform(Caller::token(TokenLevel::Daily), 'acknowledgeAlert', ['alertId' => '41']);
        $this->api->perform(Caller::token(TokenLevel::Daily), 'acknowledgeAllAlerts', []);

        $rows = $this->connection->query('SELECT action, token_id FROM audit_log ORDER BY id');
        $this->assertSame(['AcknowledgeAlertCommand', 'AcknowledgeAlertCommand'], array_column($rows, 'action'));
        $this->assertSame([$tokenId, $tokenId], array_map('intval', array_column($rows, 'token_id')));
    }

    public function testAReadCallerIsForbiddenAndNothingChanges(): void
    {
        $this->addChild('kevin');

        try {
            $this->api->perform(Caller::token(TokenLevel::Read), 'dismissClientError', ['userId' => 'kevin']);
            $this->fail('expected ActionForbidden');
        } catch (ActionForbidden $e) {
            $this->assertSame('dismissClientError', $e->action);
        }

        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testAnUnknownNameIsRefusedBeforeAnythingElse(): void
    {
        $this->expectException(UnknownAction::class);

        $this->api->perform(Caller::token(TokenLevel::Read), 'noSuchAction', []);
    }

    public function testBadInputIsAnInvalidArgumentAndNothingChanges(): void
    {
        foreach ([['alertId' => 4.0], ['alertId' => true], ['alertId' => null], []] as $input) {
            try {
                $this->api->perform(Caller::token(TokenLevel::Daily), 'acknowledgeAlert', $input);
                $this->fail('accepted ' . json_encode($input));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Missing or invalid field: alertId', $e->getMessage());
            }
        }

        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testTheSignedInParentRunsAnything(): void
    {
        $this->api->perform(Caller::parent(), 'acknowledgeAllAlerts', []);

        $this->assertCount(1, $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testActionsListsWhatTheCallerMayRun(): void
    {
        $this->assertSame([], $this->api->actions(Caller::token(TokenLevel::Read)));

        $daily = $this->api->actions(Caller::token(TokenLevel::Daily));

        $this->assertSame(
            ['dismissClientError', 'acknowledgeAlert', 'acknowledgeAllAlerts', 'approveTimeRequest', 'grantMinutes', 'unlockOverride', 'clearOverrides', 'quickBlock'],
            array_column($daily, 'name')
        );
        $this->assertSame(
            ['name' => 'approveTimeRequest', 'level' => 'daily', 'fields' => [
                ['name' => 'alertId', 'type' => 'int', 'required' => true],
                ['name' => 'minutes', 'type' => 'int', 'required' => true],
            ]],
            $daily[3]
        );
        $this->assertSame([], $daily[2]['fields']);
        $parent = $this->api->actions(Caller::parent());
        $this->assertSame(array_slice($daily, 0, 4), array_slice($parent, 0, 4));
        $this->assertContains('removeUser', array_column($parent, 'name'));
        $this->assertNotContains('removeUser', array_column($this->api->actions(Caller::token(TokenLevel::Manage)), 'name'));
        $this->assertContains('saveAlertRules', array_column($this->api->actions(Caller::token(TokenLevel::Manage)), 'name'));
        $this->assertNotContains('saveAlertRules', array_column($daily, 'name'));
    }

    public function testAManageTokenSetsWarnSecondsGloballyAndPerChildAndTheValuesAreStored(): void
    {
        $this->addChild('kevin');
        $manage = Caller::token(TokenLevel::Manage);
        $config = $this->service(ConfigRepositoryInterface::class);

        $this->api->perform($manage, 'setGlobalConfig', ['configKey' => 'warn_seconds', 'configValue' => '90']);
        $this->api->perform($manage, 'setUserConfig', ['selectedUser' => 'kevin', 'configKey' => 'warn_seconds', 'configValue' => '30']);

        $this->assertSame('90', $config->getGlobalConfigValue('warn_seconds'));
        $this->assertSame('30', $config->getUserString('kevin', 'warn_seconds'));

        $this->api->perform($manage, 'clearUserConfig', ['selectedUser' => 'kevin', 'configKey' => 'warn_seconds']);
        $this->assertNull($config->getUserString('kevin', 'warn_seconds'));
    }

    public function testAManageTokenSetsALimitsMinutesAndTimesButNotOtherKeys(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $manage = Caller::token(TokenLevel::Manage);
        $config = $this->service(ConfigRepositoryInterface::class);
        $set = fn (string $key, string $value) => $this->api->perform($manage, 'setLimitConfig', ['userId' => 'kevin', 'limitId' => $limitId, 'configKey' => $key, 'configValue' => $value]);

        $set('minutes_day', '45');
        $set('times', '08:00-12:00');

        $this->assertSame('45', $config->getLimitString($limitId, 'minutes_day'));
        $this->assertSame('08:00-12:00', $config->getLimitString($limitId, 'times'));
        try {
            $set('times', 'whenever');
            $this->fail('a bad times expression was stored');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('times', $e->getMessage());
        }
        $this->assertSame('08:00-12:00', $config->getLimitString($limitId, 'times'));
        $this->expectException(ActionForbidden::class);
        $set('warn_seconds', '5');
    }

    public function testAManageTokenCannotSetRetentionAnyCaseAndNothingChanges(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $manage = Caller::token(TokenLevel::Manage);
        $config = $this->service(ConfigRepositoryInterface::class);
        $config->setGlobalConfig('retention.days', '365');
        $inputs = [
            'setGlobalConfig' => ['configValue' => '1'],
            'setUserConfig' => ['selectedUser' => 'kevin', 'configValue' => '1'],
            'setLimitConfig' => ['userId' => 'kevin', 'limitId' => $limitId, 'configValue' => '1'],
            'clearGlobalConfig' => [],
            'clearUserConfig' => ['selectedUser' => 'kevin'],
            'clearLimitConfig' => ['userId' => 'kevin', 'limitId' => $limitId],
        ];

        foreach ($inputs as $name => $input) {
            foreach (['retention.days', 'Retention.Days', 'block_site_deadbeef', 'theme'] as $key) {
                try {
                    $this->api->perform($manage, $name, $input + ['configKey' => $key]);
                    $this->fail("$name ran for $key");
                } catch (ActionForbidden) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertSame('365', $config->getGlobalConfigValue('retention.days'));
        $this->assertNull($config->getGlobalConfigValue('block_site_deadbeef'));
        $this->assertNull($config->getGlobalConfigValue('theme'));
        $this->assertSame([], $this->connection->query('SELECT id FROM audit_log'));
    }

    public function testAnInvalidValueForAnAllowedKeyIsRefusedAndNothingChanges(): void
    {
        try {
            $this->api->perform(Caller::token(TokenLevel::Manage), 'setGlobalConfig', ['configKey' => 'warn_seconds', 'configValue' => '-1']);
            $this->fail('accepted -1');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('warn_seconds', $e->getMessage());
        }

        $this->assertNull($this->service(ConfigRepositoryInterface::class)->getGlobalConfigValue('warn_seconds'));
    }

    public function testTheSignedInParentStillSetsAnyKey(): void
    {
        $config = $this->service(ConfigRepositoryInterface::class);

        $this->api->perform(Caller::parent(), 'setGlobalConfig', ['configKey' => 'theme', 'configValue' => 'dark']);
        $this->api->perform(Caller::parent(), 'setGlobalConfig', ['configKey' => 'retention.days', 'configValue' => '30']);

        $this->assertSame('dark', $config->getGlobalConfigValue('theme'));
        $this->assertSame('30', $config->getGlobalConfigValue('retention.days'));
    }

    public function testAManageTokenCannotWriteMoreThanADayOfActivityOrOverrideMinutes(): void
    {
        $manage = Caller::token(TokenLevel::Manage);
        $today = $this->noon->format('Y-m-d');
        $attempts = [
            'setActivityMinutes' => ['userId' => 'kevin', 'classId' => 1, 'minutes' => 100000],
            'setOverrideMinutes' => ['userId' => 'kevin', 'overrideDate' => $today, 'limitId' => 1, 'minutes' => 1441],
        ];

        foreach ($attempts as $action => $input) {
            try {
                $this->api->perform($manage, $action, $input);
                $this->fail("$action accepted more than a day");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('minutes', $e->getMessage());
            }
        }
    }

    public function testTheSignedInParentIsNotHeldToADayOfOverrideMinutes(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $today = $this->noon->format('Y-m-d');

        $this->api->perform(Caller::parent(), 'setOverrideMinutes', ['userId' => 'kevin', 'overrideDate' => $today, 'limitId' => $limitId, 'minutes' => 5000]);

        $overrides = $this->service(OverrideRepositoryInterface::class)->findByUserForDate('kevin', $today);
        $this->assertSame(5000, $overrides[$limitId]['minutes']);
    }

    public function testADailyTokenRunsNoSettingAction(): void
    {
        $this->addChild('kevin');
        $limitId = $this->service(LimitManagementServiceInterface::class)->addLimit('kevin', 'Games');
        $daily = Caller::token(TokenLevel::Daily);
        $inputs = [
            'setGlobalConfig' => ['configKey' => 'warn_seconds', 'configValue' => '5'],
            'setUserConfig' => ['selectedUser' => 'kevin', 'configKey' => 'warn_seconds', 'configValue' => '5'],
            'setLimitConfig' => ['userId' => 'kevin', 'limitId' => $limitId, 'configKey' => 'minutes_day', 'configValue' => '5'],
            'clearGlobalConfig' => ['configKey' => 'warn_seconds'],
            'clearUserConfig' => ['selectedUser' => 'kevin', 'configKey' => 'warn_seconds'],
            'clearLimitConfig' => ['userId' => 'kevin', 'limitId' => $limitId, 'configKey' => 'minutes_day'],
        ];

        foreach ($inputs as $name => $input) {
            try {
                $this->api->perform($daily, $name, $input);
                $this->fail("$name ran");
            } catch (ActionForbidden) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($this->service(ConfigRepositoryInterface::class)->getGlobalConfigValue('warn_seconds'));
    }

    public function testATokenCannotSetAnAccessRuleShapedKey(): void
    {
        $this->expectException(ActionForbidden::class);

        $this->api->perform(Caller::token(TokenLevel::Manage), 'setUserConfig', ['selectedUser' => 'kevin', 'configKey' => 'allow_site_deadbeef', 'configValue' => '0']);
    }

    /** Stands in for the token the HTTP layer has authenticated; returns its id. */
    private function recordTokenIdentity(): int
    {
        $token = $this->service(ParentTokenService::class)->all()[0];
        $this->service(TokenIdentity::class)->set($token);
        return (int) $token->id;
    }
}
