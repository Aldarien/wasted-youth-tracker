<?php

namespace Zieren\WYT\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Command\AddAccessRuleCommand;
use Zieren\WYT\Application\Command\AddClassCommand;
use Zieren\WYT\Application\Command\AddClassificationCommand;
use Zieren\WYT\Application\Command\AddMappingCommand;
use Zieren\WYT\Application\Command\AddSiteRuleCommand;
use Zieren\WYT\Application\Command\ApproveClientUpdateCommand;
use Zieren\WYT\Application\Command\AssignDeviceAccountCommand;
use Zieren\WYT\Application\Command\BlockTitleCommand;
use Zieren\WYT\Application\Command\ChangeClassificationCommand;
use Zieren\WYT\Application\Command\CreateRuleFromSuggestionCommand;
use Zieren\WYT\Application\Command\CreateRuleFromTitleCommand;
use Zieren\WYT\Application\Command\MarkDeviceAccountUntrackedCommand;
use Zieren\WYT\Application\Command\PruneCommand;
use Zieren\WYT\Application\Command\ReclassifyCommand;
use Zieren\WYT\Application\Command\RemoveAccessRuleCommand;
use Zieren\WYT\Application\Command\RemoveClassCommand;
use Zieren\WYT\Application\Command\RemoveClassificationCommand;
use Zieren\WYT\Application\Command\RemoveMappingCommand;
use Zieren\WYT\Application\Command\RenameClassCommand;
use Zieren\WYT\Application\Command\RevokeDeviceCommand;
use Zieren\WYT\Application\Command\SetActivityMinutesCommand;
use Zieren\WYT\Application\Command\SetRetentionCommand;
use Zieren\WYT\Application\Command\UnassignDeviceAccountCommand;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\ValueObject\SiteName;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;
use Zieren\WYT\Application\Command\AddLimitCommand;
use Zieren\WYT\Application\Command\AddUserCommand;
use Zieren\WYT\Application\Command\ClearGlobalConfigCommand;
use Zieren\WYT\Application\Command\ClearLimitConfigCommand;
use Zieren\WYT\Application\Command\ClearOverridesCommand;
use Zieren\WYT\Application\Command\ClearUserConfigCommand;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\DismissClientErrorCommand;
use Zieren\WYT\Application\Command\FormCommandFactory;
use Zieren\WYT\Application\Command\QuickBlockCommand;
use Zieren\WYT\Application\Command\RemoveLimitCommand;
use Zieren\WYT\Application\Command\RemoveUserCommand;
use Zieren\WYT\Application\Command\RenameLimitCommand;
use Zieren\WYT\Application\Command\RenameUserCommand;
use Zieren\WYT\Application\Command\SetGlobalConfigCommand;
use Zieren\WYT\Application\Command\SetLimitConfigCommand;
use Zieren\WYT\Application\Command\SetOverrideMinutesCommand;
use Zieren\WYT\Application\Command\SetOverrideSlotsCommand;
use Zieren\WYT\Application\Command\SetUserConfigCommand;
use Zieren\WYT\Application\Command\UnlockOverrideCommand;
use Zieren\WYT\Application\ValueObject\BudgetName;
use Zieren\WYT\Application\ValueObject\Minutes;
use Zieren\WYT\Application\ValueObject\SlotExpression;

/** What the console's forms become: the exact command for each button, as the web sends them (strings). */
final class FormCommandFactoryTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: Command}> */
    public static function forms(): array
    {
        return [
            'addUser' => [['addUser' => 'Add', 'userId' => ' kevin '], new AddUserCommand('kevin')],
            'renameUser' => [
                ['renameUser' => '1', 'userId' => 'kevin', 'newName' => ' lena '],
                new RenameUserCommand('kevin', 'lena'),
            ],
            'removeUser' => [['removeUser' => '1', 'userId' => 'kevin'], new RemoveUserCommand('kevin')],
            'dismissClientError' => [
                ['dismissClientError' => '1', 'userId' => 'kevin'],
                new DismissClientErrorCommand('kevin'),
            ],
            'addLimit' => [
                ['addLimit' => '1', 'userId' => 'kevin', 'limitName' => 'Games'],
                new AddLimitCommand('kevin', new BudgetName('Games')),
            ],
            'renameLimit' => [
                ['renameLimit' => '1', 'userId' => 'kevin', 'limitId' => '4', 'limitName' => 'Play'],
                new RenameLimitCommand('kevin', 4, new BudgetName('Play')),
            ],
            'removeLimit' => [
                ['removeLimit' => '1', 'userId' => 'kevin', 'limitId' => '4'],
                new RemoveLimitCommand('kevin', 4),
            ],
            'setLimitConfig' => [
                ['setLimitConfig' => '1', 'userId' => 'kevin', 'limitId' => '4', 'configKey' => 'minutes_day', 'configValue' => '90'],
                new SetLimitConfigCommand('kevin', 4, 'minutes_day', '90'),
            ],
            'clearLimitConfig' => [
                ['clearLimitConfig' => '1', 'userId' => 'kevin', 'limitId' => '4', 'configKey' => 'minutes_day'],
                new ClearLimitConfigCommand('kevin', 4, 'minutes_day'),
            ],
            'setOverrideMinutes' => [
                ['setOverrideMinutes' => '1', 'userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => '4', 'minutes' => '30'],
                new SetOverrideMinutesCommand('kevin', '2026-03-04', 4, new Minutes(30)),
            ],
            'setOverrideSlots' => [
                ['setOverrideSlots' => '1', 'userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => '4', 'slots' => '16:00-18:00'],
                new SetOverrideSlotsCommand('kevin', '2026-03-04', 4, new SlotExpression('16:00-18:00')),
            ],
            'unlockOverride' => [
                ['unlockOverride' => '1', 'userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => '4'],
                new UnlockOverrideCommand('kevin', '2026-03-04', 4),
            ],
            'clearOverrides' => [
                ['clearOverrides' => '1', 'userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => '4'],
                new ClearOverridesCommand('kevin', '2026-03-04', 4),
            ],
            'quickBlock today' => [
                ['quickBlock' => '1', 'userId' => 'kevin', 'limitId' => '4', 'duration' => 'today'],
                new QuickBlockCommand('kevin', 4, 'today'),
            ],
            'quickBlock forever' => [
                ['quickBlock' => '1', 'userId' => 'kevin', 'limitId' => '4', 'duration' => 'forever'],
                new QuickBlockCommand('kevin', 4, 'forever'),
            ],
            'setUserConfig' => [
                ['setUserConfig' => '1', 'selectedUser' => 'kevin', 'configKey' => 'warn_seconds', 'configValue' => '60'],
                new SetUserConfigCommand('kevin', 'warn_seconds', '60'),
            ],
            'clearUserConfig' => [
                ['clearUserConfig' => '1', 'selectedUser' => 'kevin', 'configKey' => 'warn_seconds'],
                new ClearUserConfigCommand('kevin', 'warn_seconds'),
            ],
            'setGlobalConfig' => [
                ['setGlobalConfig' => '1', 'configKey' => 'warn_seconds', 'configValue' => '60'],
                new SetGlobalConfigCommand('warn_seconds', '60'),
            ],
            'clearGlobalConfig' => [
                ['clearGlobalConfig' => '1', 'configKey' => 'warn_seconds'],
                new ClearGlobalConfigCommand('warn_seconds'),
            ],
            'addClass' => [['addClass' => '1', 'className' => ' Games '], new AddClassCommand(new ClassName('Games'))],
            'renameClass' => [
                ['renameClass' => '1', 'classId' => '3', 'className' => 'Play'],
                new RenameClassCommand(3, new ClassName('Play')),
            ],
            'removeClass' => [['removeClass' => '1', 'classId' => '3'], new RemoveClassCommand(3)],
            'reclassify' => [
                ['reclassify' => '1', 'reclassifyFrom' => '2026-03-04'],
                new ReclassifyCommand(new \DateTimeImmutable('2026-03-04 00:00:00')),
            ],
            'addClassification' => [
                ['addClassification' => '1', 'classId' => '3', 'priority' => '10', 'regex' => 'minecraft'],
                new AddClassificationCommand(3, 10, new WindowTitlePattern('minecraft')),
            ],
            'addSiteRule' => [
                ['addSiteRule' => '1', 'classId' => '3', 'site' => 'youtube.com'],
                new AddSiteRuleCommand(3, new SiteName('youtube.com')),
            ],
            'changeClassification' => [
                ['changeClassification' => '1', 'classificationId' => '8', 'regex' => 'roblox', 'priority' => '5'],
                new ChangeClassificationCommand(8, new WindowTitlePattern('roblox'), 5),
            ],
            'removeClassification' => [
                ['removeClassification' => '1', 'classificationId' => '8'],
                new RemoveClassificationCommand(8),
            ],
            'setActivityMinutes' => [
                ['setActivityMinutes' => '1', 'userId' => 'kevin', 'classId' => '3', 'minutes' => '45'],
                new SetActivityMinutesCommand('kevin', 3, new Minutes(45)),
            ],
            'setActivityMinutes cleared' => [
                ['setActivityMinutes' => '1', 'userId' => 'kevin', 'classId' => '3', 'minutes' => ''],
                new SetActivityMinutesCommand('kevin', 3, null),
            ],
            'addMapping' => [
                ['addMapping' => '1', 'classId' => '3', 'limitId' => '4'],
                new AddMappingCommand(3, 4),
            ],
            'removeMapping' => [
                ['removeMapping' => '1', 'classId' => '3', 'limitId' => '4'],
                new RemoveMappingCommand(3, 4),
            ],
            'addRuleFromTitle' => [
                ['addRuleFromTitle' => '1', 'className' => 'Games', 'priority' => '10', 'title' => 'Minecraft', 'limitId' => '4'],
                new CreateRuleFromTitleCommand('Games', 10, 'Minecraft', 4),
            ],
            'addRuleFromTitle without limit' => [
                ['addRuleFromTitle' => '1', 'className' => 'Games', 'priority' => '10', 'title' => 'Minecraft', 'limitId' => ''],
                new CreateRuleFromTitleCommand('Games', 10, 'Minecraft', null),
            ],
            'addRuleFromSuggestion' => [
                ['addRuleFromSuggestion' => '1', 'className' => 'Games', 'priority' => '10', 'pattern' => 'mine.*', 'limitId' => '4'],
                new CreateRuleFromSuggestionCommand(new ClassName('Games'), 10, new WindowTitlePattern('mine.*'), 4),
            ],
            'blockTitle' => [
                ['blockTitle' => '1', 'userId' => 'kevin', 'title' => 'Minecraft'],
                new BlockTitleCommand('kevin', 'Minecraft'),
            ],
            'approveUpdate' => [['approveUpdate' => '1', 'deviceId' => '9'], new ApproveClientUpdateCommand(9)],
            'revokeDevice' => [['revokeDevice' => '1', 'deviceId' => '9'], new RevokeDeviceCommand(9)],
            'assignAccount' => [
                ['assignAccount' => '1', 'accountId' => '12', 'userId' => 'kevin'],
                new AssignDeviceAccountCommand(12, 'kevin'),
            ],
            'untrackAccount' => [['untrackAccount' => '1', 'accountId' => '12'], new MarkDeviceAccountUntrackedCommand(12)],
            'unassignAccount' => [['unassignAccount' => '1', 'accountId' => '12'], new UnassignDeviceAccountCommand(12)],
            'setRetention' => [['setRetention' => '1', 'retentionDays' => '90'], new SetRetentionCommand(90)],
            'setRetention cleared' => [['setRetention' => '1', 'retentionDays' => ''], new SetRetentionCommand(null)],
            'prune' => [
                ['prune' => '1', 'datePrune' => '2026-01-31'],
                new PruneCommand(new \DateTimeImmutable('2026-01-31 00:00:00')),
            ],
            'addAccessRule for everyone' => [
                ['addAccessRule' => '1', 'accessScope' => '', 'ruleKind' => 'site', 'ruleMode' => 'block', 'ruleMinutes' => '30', 'rulePattern' => 'youtube.com'],
                new AddAccessRuleCommand(null, new AccessRule('site', 'block', 'youtube.com')),
            ],
            'addAccessRule for a child' => [
                ['addAccessRule' => '1', 'accessScope' => ' kevin ', 'ruleKind' => 'app', 'ruleMode' => 'allow', 'rulePattern' => 'chrome.exe'],
                new AddAccessRuleCommand('kevin', new AccessRule('app', 'allow', 'chrome.exe')),
            ],
            'removeAccessRule' => [
                ['removeAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKey' => 'block_site_ab12'],
                new RemoveAccessRuleCommand('kevin', 'block_site_ab12'),
            ],
            'removeAccessRule of everyone' => [
                ['removeAccessRule' => '1', 'ruleKey' => 'block_site_ab12'],
                new RemoveAccessRuleCommand(null, 'block_site_ab12'),
            ],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('forms')]
    public function testEachFormBecomesItsCommand(array $body, Command $expected): void
    {
        $this->assertEquals($expected, (new FormCommandFactory())->create($body));
    }

    public function testAnExceptionRuleEndsMinutesFromNow(): void
    {
        $before = time();
        $command = (new FormCommandFactory())->create([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'except',
            'ruleMinutes' => '30', 'rulePattern' => 'youtube.com',
        ]);

        $this->assertInstanceOf(AddAccessRuleCommand::class, $command);
        $this->assertEqualsWithDelta($before + 1800, $command->rule->until, 5);
        $this->assertSame('kevin', $command->userId);
    }

    public function testTheFirstButtonInTheConsolesOrderWins(): void
    {
        $command = (new FormCommandFactory())->create([
            'removeUser' => '1', 'addUser' => '1', 'userId' => 'kevin', 'limitId' => '4', 'overrideDate' => '2026-03-04',
        ]);

        $this->assertInstanceOf(AddUserCommand::class, $command);
    }

    public function testABodyWithNoButtonIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No recognized command in request body');

        (new FormCommandFactory())->create(['userId' => 'kevin']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badForms(): array
    {
        return [
            'text field missing' => [['addUser' => '1']],
            'text field blank' => [['addUser' => '1', 'userId' => '   ']],
            'text field not a string' => [['addUser' => '1', 'userId' => ['kevin']]],
            'int field missing' => [['removeLimit' => '1', 'userId' => 'kevin']],
            'int field not a number' => [['removeLimit' => '1', 'userId' => 'kevin', 'limitId' => 'four']],
            'int field a decimal' => [['removeLimit' => '1', 'userId' => 'kevin', 'limitId' => '4.5']],
            'quickBlock for a duration the form never sends' => [
                ['quickBlock' => '1', 'userId' => 'kevin', 'limitId' => '4', 'duration' => 'sometimes'],
            ],
            'impossible override date' => [
                ['unlockOverride' => '1', 'userId' => 'kevin', 'overrideDate' => '2026-02-31', 'limitId' => '4'],
            ],
            'override date that is not a date' => [
                ['clearOverrides' => '1', 'userId' => 'kevin', 'overrideDate' => 'today', 'limitId' => '4'],
            ],
            'class id missing' => [['removeClass' => '1']],
            'priority not a number' => [['addClassification' => '1', 'classId' => '3', 'priority' => 'high', 'regex' => 'x']],
            'reclassify date not a date' => [['reclassify' => '1', 'reclassifyFrom' => 'yesterday']],
            'prune date missing' => [['prune' => '1']],
            'retention days not a number' => [['setRetention' => '1', 'retentionDays' => 'abc']],
            'exception without minutes' => [
                ['addAccessRule' => '1', 'ruleKind' => 'site', 'ruleMode' => 'except', 'rulePattern' => 'youtube.com'],
            ],
            'exception for too long' => [
                ['addAccessRule' => '1', 'ruleKind' => 'site', 'ruleMode' => 'except', 'ruleMinutes' => '1441', 'rulePattern' => 'youtube.com'],
            ],
            'exception for no time' => [
                ['addAccessRule' => '1', 'ruleKind' => 'site', 'ruleMode' => 'except', 'ruleMinutes' => '0', 'rulePattern' => 'youtube.com'],
            ],
            'access rule without a pattern' => [['addAccessRule' => '1', 'ruleKind' => 'site', 'ruleMode' => 'block']],
            'addRuleFromTitle without a class' => [['addRuleFromTitle' => '1', 'priority' => '1', 'title' => 'x']],
            'negative override minutes' => [
                ['setOverrideMinutes' => '1', 'userId' => 'kevin', 'overrideDate' => '2026-03-04', 'limitId' => '4', 'minutes' => '-1'],
            ],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('badForms')]
    public function testABadFormIsAnInvalidArgument(array $body): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new FormCommandFactory())->create($body);
    }

    public function testAMissingFieldIsNamedInTheMessage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid field: userId');

        (new FormCommandFactory())->create(['addUser' => '1']);
    }
}
