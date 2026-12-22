<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\Api\Action\ActionDefinition;
use Zieren\WYT\Application\Api\Action\Caller;
use Zieren\WYT\Application\Api\Action\Field;
use Zieren\WYT\Application\Api\Action\FieldType;
use Zieren\WYT\Application\Api\Action\UnknownAction;
use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\AddAccessRuleCommand;
use Zieren\WYT\Application\Command\RemoveAccessRuleCommand;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Application\Command\QuickBlockCommand;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;
use Zieren\WYT\Application\Command\UnlockOverrideCommand;
use Zieren\WYT\Domain\Security\TokenLevel;

final class ActionCatalogueTest extends TestCase
{
    public function testEveryActionDeclaresALevelOrNever(): void
    {
        $catalogue = new ActionCatalogue();

        $this->assertNotSame([], $catalogue->all());
        foreach ($catalogue->all() as $name => $definition) {
            $this->assertSame($name, $definition->name);
            $this->assertTrue($definition->level === null || $definition->level instanceof TokenLevel, $name);
            $this->assertNotSame(TokenLevel::Read, $definition->level, "$name: a Read token runs nothing");
        }
        $constructor = new \ReflectionMethod(ActionDefinition::class, '__construct');
        $this->assertFalse($constructor->getParameters()[1]->isOptional(), 'the level has no default');
    }

    public function testTheFirstActionsAreInTheCatalogue(): void
    {
        $catalogue = new ActionCatalogue();

        foreach (['dismissClientError', 'acknowledgeAlert', 'acknowledgeAllAlerts', 'approveTimeRequest'] as $name) {
            $this->assertSame(TokenLevel::Daily, $catalogue->find($name)?->level, $name);
        }
        $this->assertNull($catalogue->find('noSuchAction'));
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function intInputs(): array
    {
        return [
            'int' => [7, true],
            'numeric string' => ['7', true],
            'negative string' => ['-5', true],
            'float' => [7.0, false],
            'bool' => [true, false],
            'array' => [[], false],
            'null' => [null, false],
            'empty string' => ['', false],
            'text' => ['seven', false],
            'decimal string' => ['7.5', false],
        ];
    }

    #[DataProvider('intInputs')]
    public function testIntFieldsAcceptIntsAndNumericStringsOnly(mixed $value, bool $accepted): void
    {
        if (!$accepted) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Missing or invalid field: alertId');
        }

        $parsed = (new Field('alertId', FieldType::Int))->parse(['alertId' => $value]);

        $this->assertSame((int) $value, $parsed);
    }

    public function testAnOptionalIntMayBeLeftOut(): void
    {
        $field = new Field('limitId', FieldType::OptionalInt);

        $this->assertNull($field->parse([]));
        $this->assertNull($field->parse(['limitId' => '']));
        $this->assertSame(4, $field->parse(['limitId' => '4']));
        $this->expectException(\InvalidArgumentException::class);
        $field->parse(['limitId' => 4.5]);
    }

    public function testStringFieldsAreTrimmedAndMustBeStrings(): void
    {
        $field = new Field('userId', FieldType::String);

        $this->assertSame('kevin', $field->parse(['userId' => '  kevin ']));
        foreach ([7, ['kevin'], null, true, '', '   '] as $bad) {
            try {
                $field->parse(['userId' => $bad]);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Missing or invalid field: userId', $e->getMessage());
            }
        }
    }

    public function testDateFieldReadsARealCalendarDate(): void
    {
        $date = (new Field('day', FieldType::Date))->parse(['day' => ' 2026-02-28 ']);

        $this->assertSame('2026-02-28 00:00:00', $date->format('Y-m-d H:i:s'));
    }

    #[DataProvider('impossibleDates')]
    public function testDateFieldRejectsImpossibleDates(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid field: day');

        (new Field('day', FieldType::Date))->parse(['day' => $value]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function impossibleDates(): array
    {
        return [
            'february 31st' => ['2026-02-31'],
            'month 13' => ['2026-13-01'],
            'not a date' => ['tomorrow'],
            'wrong order' => ['31-01-2026'],
            'unpadded' => ['2026-2-3'],
            'int' => [20260203],
            'null' => [null],
        ];
    }

    public function testBoolFieldsAreFalseWhenLeftOutAndRejectOtherTypes(): void
    {
        $field = new Field('limitReached', FieldType::Bool);

        $this->assertFalse($field->parse([]));
        $this->assertTrue($field->parse(['limitReached' => true]));
        foreach (['true', 1, 'on', []] as $bad) {
            try {
                $field->parse(['limitReached' => $bad]);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnknownFieldsAreIgnored(): void
    {
        $definition = (new ActionCatalogue())->find('approveTimeRequest');
        $this->assertNotNull($definition);

        $parsed = $definition->parse(['alertId' => '3', 'minutes' => 15, 'userId' => 'x', 'surprise' => ['a']]);

        $this->assertSame(['alertId' => 3, 'minutes' => 15], $parsed);
    }

    public function testFieldsAreListedWithTheirTypeAndWhetherTheyAreRequired(): void
    {
        $definition = new ActionDefinition(
            'probe',
            TokenLevel::Manage,
            [new Field('a', FieldType::String), new Field('b', FieldType::OptionalInt), new Field('c', FieldType::Bool)],
            static fn (array $in) => new AcknowledgeAlertCommand(null)
        );

        $this->assertSame(
            [
                'name' => 'probe',
                'level' => 'manage',
                'fields' => [
                    ['name' => 'a', 'type' => 'string', 'required' => true],
                    ['name' => 'b', 'type' => 'int', 'required' => false],
                    ['name' => 'c', 'type' => 'bool', 'required' => false],
                ],
            ],
            $definition->describe()
        );
    }

    public function testAFieldWithANoteListsIt(): void
    {
        $field = new Field('m', FieldType::OptionalInt, 'Required when x is y.');

        $this->assertSame(
            ['name' => 'm', 'type' => 'int', 'required' => false, 'note' => 'Required when x is y.'],
            $field->describe()
        );
    }

    public function testOnlyTheMinutesOfAnExceptionCarryANote(): void
    {
        $notes = [];
        foreach ((new ActionCatalogue())->all() as $name => $action) {
            foreach ($action->fields as $field) {
                if (array_key_exists('note', $field->describe())) {
                    $notes["$name.{$field->name}"] = $field->describe()['note'];
                }
            }
        }

        $this->assertSame(['addAccessRule.ruleMinutes' => 'Required when ruleMode is except, 1 to 1440'], $notes);
    }

    public function testCallerLevels(): void
    {
        $now = new DateTimeImmutable('2026-12-12 12:00');
        $build = static fn (array $in) => new AcknowledgeAlertCommand(null);
        $never = new ActionDefinition('never', null, [], $build);
        $daily = new ActionDefinition('daily', TokenLevel::Daily, [], $build);
        $manage = new ActionDefinition('manage', TokenLevel::Manage, [], $build);

        $this->assertTrue(Caller::parent()->mayRun($never, [], $now));
        $this->assertTrue(Caller::parent()->mayRun($manage, [], $now));
        $this->assertFalse(Caller::token(TokenLevel::Manage)->mayRun($never, [], $now));
        $this->assertTrue(Caller::token(TokenLevel::Manage)->mayRun($daily, [], $now));
        $this->assertTrue(Caller::token(TokenLevel::Daily)->mayRun($daily, [], $now));
        $this->assertFalse(Caller::token(TokenLevel::Daily)->mayRun($manage, [], $now));
        foreach ([$never, $daily, $manage] as $definition) {
            $this->assertFalse(Caller::token(TokenLevel::Read)->mayRun($definition, [], $now), $definition->name);
        }
        foreach ((new ActionCatalogue())->all() as $definition) {
            $this->assertFalse(Caller::token(TokenLevel::Read)->mayRun($definition, [], $now), $definition->name);
        }
    }

    public function testTheLevelMayDependOnTheInput(): void
    {
        $now = new DateTimeImmutable('2026-12-12 12:00');
        $definition = new ActionDefinition(
            'byDay',
            TokenLevel::Daily,
            [new Field('day', FieldType::Date)],
            static fn (array $in) => new AcknowledgeAlertCommand(null),
            static fn (array $in, DateTimeImmutable $now) => $in['day'] == $now->setTime(0, 0) ? TokenLevel::Daily : TokenLevel::Manage
        );
        $today = $definition->parse(['day' => '2026-12-12']);
        $other = $definition->parse(['day' => '2026-12-11']);

        $this->assertTrue(Caller::token(TokenLevel::Daily)->mayRun($definition, $today, $now));
        $this->assertFalse(Caller::token(TokenLevel::Daily)->mayRun($definition, $other, $now));
        $this->assertTrue(Caller::token(TokenLevel::Manage)->mayRun($definition, $other, $now));
    }

    /** @return array<string, array{0: string, 1: ?TokenLevel}> */
    public static function movedActions(): array
    {
        $manage = TokenLevel::Manage;
        return [
            'addUser' => ['addUser', $manage],
            'renameUser' => ['renameUser', $manage],
            'removeUser' => ['removeUser', null],
            'addLimit' => ['addLimit', $manage],
            'renameLimit' => ['renameLimit', $manage],
            'removeLimit' => ['removeLimit', $manage],
            'setLimitConfig' => ['setLimitConfig', $manage],
            'clearLimitConfig' => ['clearLimitConfig', $manage],
            'setOverrideMinutes' => ['setOverrideMinutes', $manage],
            'setOverrideSlots' => ['setOverrideSlots', $manage],
            'grantMinutes' => ['grantMinutes', TokenLevel::Daily],
            'unlockOverride' => ['unlockOverride', TokenLevel::Daily],
            'clearOverrides' => ['clearOverrides', TokenLevel::Daily],
            'quickBlock' => ['quickBlock', TokenLevel::Daily],
            'setUserConfig' => ['setUserConfig', $manage],
            'clearUserConfig' => ['clearUserConfig', $manage],
            'setGlobalConfig' => ['setGlobalConfig', $manage],
            'clearGlobalConfig' => ['clearGlobalConfig', $manage],
            'saveAlertRules' => ['saveAlertRules', $manage],
            'addClass' => ['addClass', $manage],
            'renameClass' => ['renameClass', $manage],
            'removeClass' => ['removeClass', $manage],
            'reclassify' => ['reclassify', $manage],
            'addClassification' => ['addClassification', $manage],
            'addSiteRule' => ['addSiteRule', $manage],
            'changeClassification' => ['changeClassification', $manage],
            'removeClassification' => ['removeClassification', $manage],
            'setActivityMinutes' => ['setActivityMinutes', $manage],
            'addMapping' => ['addMapping', $manage],
            'removeMapping' => ['removeMapping', $manage],
            'addRuleFromTitle' => ['addRuleFromTitle', $manage],
            'addRuleFromSuggestion' => ['addRuleFromSuggestion', $manage],
            'blockTitle' => ['blockTitle', $manage],
            'approveUpdate' => ['approveUpdate', $manage],
            'revokeDevice' => ['revokeDevice', null],
            'assignAccount' => ['assignAccount', null],
            'untrackAccount' => ['untrackAccount', null],
            'unassignAccount' => ['unassignAccount', null],
            'setRetention' => ['setRetention', null],
            'prune' => ['prune', null],
            'addAccessRule' => ['addAccessRule', $manage],
            'removeAccessRule' => ['removeAccessRule', $manage],
        ];
    }

    public function testGrantMinutesBuildsItsCommandFromTrimmedFields(): void
    {
        $command = (new ActionCatalogue())->build('grantMinutes', ['userId' => ' kevin ', 'limitId' => '4', 'minutes' => 30]);

        $this->assertEquals(new \Zieren\WYT\Application\Command\GrantMinutesCommand('kevin', 4, 30), $command);
    }

    public function testGrantMinutesRefusesAFloatAndABoolForMinutes(): void
    {
        foreach ([1.5, true, null] as $bad) {
            try {
                (new ActionCatalogue())->build('grantMinutes', ['userId' => 'kevin', 'limitId' => 4, 'minutes' => $bad]);
                $this->fail('Expected a refusal for ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheCatalogueHoldsExactlyTheConsolesActions(): void
    {
        $expected = [
            'dismissClientError', 'acknowledgeAlert', 'acknowledgeAllAlerts', 'approveTimeRequest', 'saveAlertRules',
            'addUser', 'renameUser', 'removeUser', 'addLimit', 'renameLimit', 'removeLimit',
            'setLimitConfig', 'clearLimitConfig', 'setOverrideMinutes', 'setOverrideSlots', 'unlockOverride',
            'clearOverrides', 'quickBlock', 'setUserConfig', 'clearUserConfig', 'setGlobalConfig', 'clearGlobalConfig',
            'addClass', 'renameClass', 'removeClass', 'reclassify', 'addClassification', 'addSiteRule',
            'changeClassification', 'removeClassification', 'setActivityMinutes', 'addMapping', 'removeMapping',
            'addRuleFromTitle', 'addRuleFromSuggestion', 'blockTitle', 'approveUpdate', 'revokeDevice',
            'assignAccount', 'untrackAccount', 'unassignAccount', 'setRetention', 'prune', 'addAccessRule',
            'removeAccessRule', 'grantMinutes',
        ];
        $actual = array_keys((new ActionCatalogue())->all());
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    public function testAnExceptionRuleEndsAtTheInjectedClocksNowPlusItsMinutes(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-12-12 12:00:00'));
        $command = (new ActionCatalogue($clock))->build('addAccessRule', [
            'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'except', 'ruleMinutes' => '30', 'rulePattern' => 'youtube.com',
        ]);

        $this->assertInstanceOf(AddAccessRuleCommand::class, $command);
        $this->assertSame($clock->now()->getTimestamp() + 1800, $command->rule->until);
    }

    public function testABlankScopeMeansEveryoneAndANonTextScopeIsRefused(): void
    {
        $catalogue = new ActionCatalogue();
        $command = $catalogue->build('removeAccessRule', ['accessScope' => '  ', 'ruleKey' => 'block_site_ab12']);

        $this->assertInstanceOf(RemoveAccessRuleCommand::class, $command);
        $this->assertNull($command->userId);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid field: accessScope');
        $catalogue->build('removeAccessRule', ['accessScope' => 5, 'ruleKey' => 'block_site_ab12']);
    }

    #[DataProvider('movedActions')]
    public function testTheMovedActionsAreCatalogued(string $name, ?TokenLevel $level): void
    {
        $definition = (new ActionCatalogue())->find($name);

        $this->assertNotNull($definition, $name);
        $this->assertSame($level, $definition->level, $name);
    }

    public function testBuildTurnsAnInputIntoItsCommand(): void
    {
        $catalogue = new ActionCatalogue();

        $this->assertEquals(new QuickBlockCommand('kevin', 4, 'today'), $catalogue->build('quickBlock', ['userId' => 'kevin', 'limitId' => '4', 'duration' => 'today']));
        $this->assertEquals(new SetAlertRulesCommand(true, 15, 0), $catalogue->build('saveAlertRules', ['limitReached' => true, 'offlineMinutes' => '15', 'unclassifiedMinutes' => 0]));
        $this->assertEquals(new SetAlertRulesCommand(false, 15, 0), $catalogue->build('saveAlertRules', ['offlineMinutes' => '15', 'unclassifiedMinutes' => 0]));
    }

    public function testBuildOfAnUnknownNameIsRefused(): void
    {
        $this->expectException(UnknownAction::class);

        (new ActionCatalogue())->build('noSuchAction', []);
    }

    #[DataProvider('alertRuleRanges')]
    public function testAlertRulesStayWithinTheirRanges(int $offline, int $unclassified, bool $accepted): void
    {
        if (!$accepted) {
            $this->expectException(\InvalidArgumentException::class);
        }

        $command = (new ActionCatalogue())->build('saveAlertRules', ['offlineMinutes' => $offline, 'unclassifiedMinutes' => $unclassified]);

        $this->assertEquals(new SetAlertRulesCommand(false, $offline, $unclassified), $command);
    }

    /** @return array<string, array{0: int, 1: int, 2: bool}> */
    public static function alertRuleRanges(): array
    {
        return [
            'lowest' => [0, 0, true],
            'highest' => [10080, 1440, true],
            'offline too long' => [10081, 0, false],
            'unclassified too long' => [0, 1441, false],
            'negative' => [-5, 1, false],
        ];
    }

    public function testQuickBlockOnlyKnowsNowTodayAndForever(): void
    {
        $catalogue = new ActionCatalogue();
        foreach (['now', 'today', 'forever'] as $duration) {
            $this->assertEquals(new QuickBlockCommand('kevin', 4, $duration), $catalogue->build('quickBlock', ['userId' => 'kevin', 'limitId' => 4, 'duration' => $duration]));
        }

        $this->expectException(\InvalidArgumentException::class);

        $catalogue->build('quickBlock', ['userId' => 'kevin', 'limitId' => 4, 'duration' => 'sometimes']);
    }

    public function testQuickBlockForeverNeedsManageTheRestDaily(): void
    {
        $now = new DateTimeImmutable('2026-12-12 12:00');
        $definition = (new ActionCatalogue())->find('quickBlock');
        $this->assertNotNull($definition);
        $input = static fn (string $duration): array => $definition->parse(['userId' => 'kevin', 'limitId' => 4, 'duration' => $duration]);

        $this->assertTrue(Caller::token(TokenLevel::Daily)->mayRun($definition, $input('now'), $now));
        $this->assertTrue(Caller::token(TokenLevel::Daily)->mayRun($definition, $input('today'), $now));
        $this->assertFalse(Caller::token(TokenLevel::Daily)->mayRun($definition, $input('forever'), $now));
        $this->assertTrue(Caller::token(TokenLevel::Manage)->mayRun($definition, $input('forever'), $now));
    }

    /** @return array<string, array{0: string}> */
    public static function dayOverrideActions(): array
    {
        return ['unlockOverride' => ['unlockOverride'], 'clearOverrides' => ['clearOverrides']];
    }

    #[DataProvider('dayOverrideActions')]
    public function testUnlockAndClearAreDailyOnlyForToday(string $name): void
    {
        $now = new DateTimeImmutable('2026-12-12 23:59');
        $definition = (new ActionCatalogue())->find($name);
        $this->assertNotNull($definition);
        $input = static fn (string $date): array => $definition->parse(['userId' => 'kevin', 'overrideDate' => $date, 'limitId' => 4]);
        $daily = Caller::token(TokenLevel::Daily);

        $this->assertTrue($daily->mayRun($definition, $input('2026-12-12'), $now));
        $this->assertFalse($daily->mayRun($definition, $input('2026-12-11'), $now));
        $this->assertFalse($daily->mayRun($definition, $input('2026-12-13'), $now));
        $this->assertTrue(Caller::token(TokenLevel::Manage)->mayRun($definition, $input('2026-12-11'), $now));
        $this->assertTrue(Caller::parent()->mayRun($definition, $input('2026-12-13'), $now));
    }

    #[DataProvider('overrideActions')]
    public function testAnOverrideDateMustBeARealDate(string $name): void
    {
        $definition = (new ActionCatalogue())->find($name);
        $this->assertNotNull($definition);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid field: overrideDate');

        $definition->parse(['userId' => 'kevin', 'overrideDate' => '2026-02-31', 'limitId' => 4, 'minutes' => 5, 'slots' => '10:00-11:00']);
    }

    /** @return array<string, array{0: string}> */
    public static function overrideActions(): array
    {
        return [
            'setOverrideMinutes' => ['setOverrideMinutes'], 'setOverrideSlots' => ['setOverrideSlots'],
            'unlockOverride' => ['unlockOverride'], 'clearOverrides' => ['clearOverrides'],
        ];
    }

    public function testTheOverrideCommandsKeepTheDateAsYmd(): void
    {
        $this->assertEquals(
            new UnlockOverrideCommand('kevin', '2026-03-04', 4),
            (new ActionCatalogue())->build('unlockOverride', ['userId' => 'kevin', 'overrideDate' => ' 2026-03-04 ', 'limitId' => '4'])
        );
    }
}
