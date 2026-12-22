<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\Command\CommandBus;
use Zieren\WYT\Infrastructure\Http\App;

/** A command the catalogue builds that no handler takes would fail only at run time, for a token. */
final class ActionCatalogueHandlersTest extends TestCase
{
    /** @return array<string, array<string, mixed>> a valid input for each action of the catalogue */
    private static function samples(): array
    {
        $scope = ['accessScope' => 'kevin'];
        return [
            'dismissClientError' => ['userId' => 'kevin'],
            'acknowledgeAlert' => ['alertId' => 1],
            'acknowledgeAllAlerts' => [],
            'grantMinutes' => ['userId' => 'kevin', 'limitId' => 1, 'minutes' => 15],
            'approveTimeRequest' => ['alertId' => 1, 'minutes' => 15],
            'saveAlertRules' => ['limitReached' => true, 'offlineMinutes' => 30, 'unclassifiedMinutes' => 30],
            'addUser' => ['userId' => 'kevin'],
            'renameUser' => ['userId' => 'kevin', 'newName' => 'lena'],
            'removeUser' => ['userId' => 'kevin'],
            'addLimit' => ['userId' => 'kevin', 'limitName' => 'Games'],
            'renameLimit' => ['userId' => 'kevin', 'limitId' => 1, 'limitName' => 'Play'],
            'removeLimit' => ['userId' => 'kevin', 'limitId' => 1],
            'setLimitConfig' => ['userId' => 'kevin', 'limitId' => 1, 'configKey' => 'minutes_day', 'configValue' => '60'],
            'clearLimitConfig' => ['userId' => 'kevin', 'limitId' => 1, 'configKey' => 'minutes_day'],
            'setOverrideMinutes' => ['userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => 1, 'minutes' => 30],
            'setOverrideSlots' => ['userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => 1, 'slots' => '16:00-18:00'],
            'unlockOverride' => ['userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => 1],
            'clearOverrides' => ['userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => 1],
            'quickBlock' => ['userId' => 'kevin', 'limitId' => 1, 'duration' => 'now'],
            'setUserConfig' => ['selectedUser' => 'kevin', 'configKey' => 'warn_seconds', 'configValue' => '60'],
            'clearUserConfig' => ['selectedUser' => 'kevin', 'configKey' => 'warn_seconds'],
            'setGlobalConfig' => ['configKey' => 'warn_seconds', 'configValue' => '60'],
            'clearGlobalConfig' => ['configKey' => 'warn_seconds'],
            'addClass' => ['className' => 'Games'],
            'renameClass' => ['classId' => 1, 'className' => 'Play'],
            'removeClass' => ['classId' => 1],
            'reclassify' => ['reclassifyFrom' => '2026-03-04'],
            'addClassification' => ['classId' => 1, 'priority' => 10, 'regex' => 'minecraft'],
            'addSiteRule' => ['classId' => 1, 'site' => 'youtube.com'],
            'changeClassification' => ['classificationId' => 1, 'regex' => 'roblox', 'priority' => 5],
            'removeClassification' => ['classificationId' => 1],
            'setActivityMinutes' => ['userId' => 'kevin', 'classId' => 1, 'minutes' => 45],
            'addMapping' => ['classId' => 1, 'limitId' => 1],
            'removeMapping' => ['classId' => 1, 'limitId' => 1],
            'addRuleFromTitle' => ['className' => 'Games', 'priority' => 10, 'title' => 'Minecraft'],
            'addRuleFromSuggestion' => ['className' => 'Games', 'priority' => 10, 'pattern' => 'mine.*'],
            'blockTitle' => ['userId' => 'kevin', 'title' => 'Minecraft'],
            'approveUpdate' => ['deviceId' => 1],
            'revokeDevice' => ['deviceId' => 1],
            'assignAccount' => ['accountId' => 1, 'userId' => 'kevin'],
            'untrackAccount' => ['accountId' => 1],
            'unassignAccount' => ['accountId' => 1],
            'setRetention' => ['retentionDays' => 90],
            'prune' => ['datePrune' => '2026-01-31'],
            'addAccessRule' => $scope + ['ruleKind' => 'site', 'ruleMode' => 'block', 'rulePattern' => 'youtube.com'],
            'removeAccessRule' => $scope + ['ruleKey' => 'block_site_ab12'],
        ];
    }

    public function testEverySampleIsForAnActionOfTheCatalogueAndTheOtherWayRound(): void
    {
        $names = array_keys((new ActionCatalogue())->all());
        $samples = array_keys(self::samples());
        sort($names);
        sort($samples);

        $this->assertSame($names, $samples);
    }

    public function testEveryCatalogueCommandHasAHandler(): void
    {
        $container = App::create(dirname(__DIR__, 2) . '/bootstrap')->getContainer();
        $this->assertNotNull($container);
        $bus = $container->get(CommandBus::class);
        $catalogue = new ActionCatalogue();

        foreach (self::samples() as $name => $input) {
            $command = $catalogue->build($name, $input);
            $this->assertTrue($bus->hasHandler($command::class), "$name: no handler for " . $command::class);
        }
        $this->assertFalse($bus->hasHandler(\stdClass::class));
    }
}
