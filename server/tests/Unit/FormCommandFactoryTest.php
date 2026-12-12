<?php

namespace Zieren\WYT\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('forms')]
    public function testEachFormBecomesItsCommand(array $body, Command $expected): void
    {
        $this->assertEquals($expected, (new FormCommandFactory())->create($body));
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
