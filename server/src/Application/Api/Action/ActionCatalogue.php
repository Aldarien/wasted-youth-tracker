<?php

namespace Zieren\WYT\Application\Api\Action;

use DateTimeImmutable;
use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\AddLimitCommand;
use Zieren\WYT\Application\Command\AddUserCommand;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\ClearGlobalConfigCommand;
use Zieren\WYT\Application\Command\ClearLimitConfigCommand;
use Zieren\WYT\Application\Command\ClearOverridesCommand;
use Zieren\WYT\Application\Command\ClearUserConfigCommand;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\DismissClientErrorCommand;
use Zieren\WYT\Application\Command\QuickBlockCommand;
use Zieren\WYT\Application\Command\RemoveLimitCommand;
use Zieren\WYT\Application\Command\RemoveUserCommand;
use Zieren\WYT\Application\Command\RenameLimitCommand;
use Zieren\WYT\Application\Command\RenameUserCommand;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;
use Zieren\WYT\Application\Command\SetGlobalConfigCommand;
use Zieren\WYT\Application\Command\SetLimitConfigCommand;
use Zieren\WYT\Application\Command\SetOverrideMinutesCommand;
use Zieren\WYT\Application\Command\SetOverrideSlotsCommand;
use Zieren\WYT\Application\Command\SetUserConfigCommand;
use Zieren\WYT\Application\Command\UnlockOverrideCommand;
use Zieren\WYT\Application\ValueObject\BudgetName;
use Zieren\WYT\Application\ValueObject\Minutes;
use Zieren\WYT\Application\ValueObject\SlotExpression;
use Zieren\WYT\Domain\Security\TokenLevel;

/** Every write a parent can make, by the name of the console button that makes it. */
final class ActionCatalogue
{
    /** @var array<string, ActionDefinition> */
    private array $actions = [];

    public function __construct()
    {
        $this->registerAlerts();
        $this->registerChildrenAndLimits();
        $this->registerOverrides();
        $this->registerSettings();
    }

    public function find(string $name): ?ActionDefinition
    {
        return $this->actions[$name] ?? null;
    }

    /** @return array<string, ActionDefinition> */
    public function all(): array
    {
        return $this->actions;
    }

    /**
     * The command a named action makes of this input, whoever asks: the level is the caller's to check.
     *
     * @param array<array-key, mixed> $input
     * @throws UnknownAction
     * @throws \InvalidArgumentException when the input does not fit
     */
    public function build(string $name, array $input): Command
    {
        $definition = $this->find($name) ?? throw new UnknownAction($name);
        return $definition->command($definition->parse($input));
    }

    private function registerAlerts(): void
    {
        $this->add(new ActionDefinition(
            'dismissClientError',
            TokenLevel::Daily,
            [new Field('userId', FieldType::String)],
            static fn (array $in) => new DismissClientErrorCommand($in['userId'])
        ));
        $this->add(new ActionDefinition(
            'acknowledgeAlert',
            TokenLevel::Daily,
            [new Field('alertId', FieldType::Int)],
            static fn (array $in) => new AcknowledgeAlertCommand($in['alertId'])
        ));
        $this->add(new ActionDefinition(
            'acknowledgeAllAlerts',
            TokenLevel::Daily,
            [],
            static fn (array $in) => new AcknowledgeAlertCommand(null)
        ));
        $this->add(new ActionDefinition(
            'approveTimeRequest',
            TokenLevel::Daily,
            [new Field('alertId', FieldType::Int), new Field('minutes', FieldType::Int)],
            static fn (array $in) => new ApproveTimeRequestCommand($in['alertId'], $in['minutes'])
        ));
        $this->add(new ActionDefinition(
            'saveAlertRules',
            TokenLevel::Manage,
            [
                new Field('limitReached', FieldType::Bool),
                new Field('offlineMinutes', FieldType::Int),
                new Field('unclassifiedMinutes', FieldType::Int),
            ],
            static function (array $in): Command {
                // The ranges the alerts form offers.
                if ($in['offlineMinutes'] < 0 || $in['offlineMinutes'] > 10080
                    || $in['unclassifiedMinutes'] < 0 || $in['unclassifiedMinutes'] > 1440) {
                    throw new \InvalidArgumentException('Minutes must be whole numbers within range.');
                }
                return new SetAlertRulesCommand($in['limitReached'], $in['offlineMinutes'], $in['unclassifiedMinutes']);
            }
        ));
    }

    private function registerChildrenAndLimits(): void
    {
        $user = new Field('userId', FieldType::String);
        $limit = new Field('limitId', FieldType::Int);
        $limitName = new Field('limitName', FieldType::String);

        $this->add(new ActionDefinition('addUser', TokenLevel::Manage, [$user], static fn (array $in) => new AddUserCommand($in['userId'])));
        $this->add(new ActionDefinition(
            'renameUser',
            TokenLevel::Manage,
            [$user, new Field('newName', FieldType::String)],
            static fn (array $in) => new RenameUserCommand($in['userId'], $in['newName'])
        ));
        $this->add(new ActionDefinition('removeUser', null, [$user], static fn (array $in) => new RemoveUserCommand($in['userId'])));
        $this->add(new ActionDefinition(
            'addLimit',
            TokenLevel::Manage,
            [$user, $limitName],
            static fn (array $in) => new AddLimitCommand($in['userId'], new BudgetName($in['limitName']))
        ));
        $this->add(new ActionDefinition(
            'renameLimit',
            TokenLevel::Manage,
            [$user, $limit, $limitName],
            static fn (array $in) => new RenameLimitCommand($in['userId'], $in['limitId'], new BudgetName($in['limitName']))
        ));
        $this->add(new ActionDefinition(
            'removeLimit',
            TokenLevel::Manage,
            [$user, $limit],
            static fn (array $in) => new RemoveLimitCommand($in['userId'], $in['limitId'])
        ));
    }

    /** Overrides of one day: today's are for a daily token, any other day needs manage. */
    private function registerOverrides(): void
    {
        $user = new Field('userId', FieldType::String);
        $date = new Field('overrideDate', FieldType::Date);
        $limit = new Field('limitId', FieldType::Int);
        $day = static fn (DateTimeImmutable $date): string => $date->format('Y-m-d');
        $levelByDate = static fn (array $in, DateTimeImmutable $now): TokenLevel => $day($in['overrideDate']) === $day($now)
            ? TokenLevel::Daily
            : TokenLevel::Manage;

        $this->add(new ActionDefinition(
            'setOverrideMinutes',
            TokenLevel::Manage,
            [$user, $date, $limit, new Field('minutes', FieldType::Int)],
            static fn (array $in) => new SetOverrideMinutesCommand($in['userId'], $day($in['overrideDate']), $in['limitId'], new Minutes($in['minutes']))
        ));
        $this->add(new ActionDefinition(
            'setOverrideSlots',
            TokenLevel::Manage,
            [$user, $date, $limit, new Field('slots', FieldType::String)],
            static fn (array $in) => new SetOverrideSlotsCommand($in['userId'], $day($in['overrideDate']), $in['limitId'], new SlotExpression($in['slots']))
        ));
        $this->add(new ActionDefinition(
            'unlockOverride',
            TokenLevel::Daily,
            [$user, $date, $limit],
            static fn (array $in) => new UnlockOverrideCommand($in['userId'], $day($in['overrideDate']), $in['limitId']),
            $levelByDate
        ));
        $this->add(new ActionDefinition(
            'clearOverrides',
            TokenLevel::Daily,
            [$user, $date, $limit],
            static fn (array $in) => new ClearOverridesCommand($in['userId'], $day($in['overrideDate']), $in['limitId']),
            $levelByDate
        ));
        $this->add(new ActionDefinition(
            'quickBlock',
            TokenLevel::Daily,
            [$user, $limit, new Field('duration', FieldType::String)],
            static function (array $in): Command {
                if (!in_array($in['duration'], ['now', 'today', 'forever'], true)) {
                    throw new \InvalidArgumentException('Block for now, today or forever.');
                }
                return new QuickBlockCommand($in['userId'], $in['limitId'], $in['duration']);
            },
            static fn (array $in, DateTimeImmutable $now): TokenLevel => $in['duration'] === 'forever' ? TokenLevel::Manage : TokenLevel::Daily
        ));
    }

    /** Settings by key and value: per limit, per child and global. */
    private function registerSettings(): void
    {
        $user = new Field('userId', FieldType::String);
        $limit = new Field('limitId', FieldType::Int);
        $selected = new Field('selectedUser', FieldType::String);
        $key = new Field('configKey', FieldType::String);
        $value = new Field('configValue', FieldType::String);

        $this->add(new ActionDefinition(
            'setLimitConfig',
            TokenLevel::Manage,
            [$user, $limit, $key, $value],
            static fn (array $in) => new SetLimitConfigCommand($in['userId'], $in['limitId'], $in['configKey'], $in['configValue'])
        ));
        $this->add(new ActionDefinition(
            'clearLimitConfig',
            TokenLevel::Manage,
            [$user, $limit, $key],
            static fn (array $in) => new ClearLimitConfigCommand($in['userId'], $in['limitId'], $in['configKey'])
        ));
        $this->add(new ActionDefinition(
            'setUserConfig',
            TokenLevel::Manage,
            [$selected, $key, $value],
            static fn (array $in) => new SetUserConfigCommand($in['selectedUser'], $in['configKey'], $in['configValue'])
        ));
        $this->add(new ActionDefinition(
            'clearUserConfig',
            TokenLevel::Manage,
            [$selected, $key],
            static fn (array $in) => new ClearUserConfigCommand($in['selectedUser'], $in['configKey'])
        ));
        $this->add(new ActionDefinition(
            'setGlobalConfig',
            TokenLevel::Manage,
            [$key, $value],
            static fn (array $in) => new SetGlobalConfigCommand($in['configKey'], $in['configValue'])
        ));
        $this->add(new ActionDefinition(
            'clearGlobalConfig',
            TokenLevel::Manage,
            [$key],
            static fn (array $in) => new ClearGlobalConfigCommand($in['configKey'])
        ));
    }

    private function add(ActionDefinition $action): void
    {
        $this->actions[$action->name] = $action;
    }
}
