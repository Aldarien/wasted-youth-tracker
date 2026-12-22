<?php

namespace Zieren\WYT\Application\Api\Action;

use DateTimeImmutable;
use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\AddAccessRuleCommand;
use Zieren\WYT\Application\Command\AddClassCommand;
use Zieren\WYT\Application\Command\AddClassificationCommand;
use Zieren\WYT\Application\Command\AddLimitCommand;
use Zieren\WYT\Application\Command\AddMappingCommand;
use Zieren\WYT\Application\Command\AddSiteRuleCommand;
use Zieren\WYT\Application\Command\AddUserCommand;
use Zieren\WYT\Application\Command\ApproveClientUpdateCommand;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\AssignDeviceAccountCommand;
use Zieren\WYT\Application\Command\BlockTitleCommand;
use Zieren\WYT\Application\Command\ChangeClassificationCommand;
use Zieren\WYT\Application\Command\ClearGlobalConfigCommand;
use Zieren\WYT\Application\Command\ClearLimitConfigCommand;
use Zieren\WYT\Application\Command\ClearOverridesCommand;
use Zieren\WYT\Application\Command\ClearUserConfigCommand;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\CreateRuleFromSuggestionCommand;
use Zieren\WYT\Application\Command\CreateRuleFromTitleCommand;
use Zieren\WYT\Application\Command\DismissClientErrorCommand;
use Zieren\WYT\Application\Command\GrantMinutesCommand;
use Zieren\WYT\Application\Command\MarkDeviceAccountUntrackedCommand;
use Zieren\WYT\Application\Command\PruneCommand;
use Zieren\WYT\Application\Command\QuickBlockCommand;
use Zieren\WYT\Application\Command\ReclassifyCommand;
use Zieren\WYT\Application\Command\RemoveAccessRuleCommand;
use Zieren\WYT\Application\Command\RemoveClassCommand;
use Zieren\WYT\Application\Command\RemoveClassificationCommand;
use Zieren\WYT\Application\Command\RemoveLimitCommand;
use Zieren\WYT\Application\Command\RemoveMappingCommand;
use Zieren\WYT\Application\Command\RemoveUserCommand;
use Zieren\WYT\Application\Command\RenameClassCommand;
use Zieren\WYT\Application\Command\RenameLimitCommand;
use Zieren\WYT\Application\Command\RenameUserCommand;
use Zieren\WYT\Application\Command\RevokeDeviceCommand;
use Zieren\WYT\Application\Command\SetActivityMinutesCommand;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;
use Zieren\WYT\Application\Command\SetGlobalConfigCommand;
use Zieren\WYT\Application\Command\SetLimitConfigCommand;
use Zieren\WYT\Application\Command\SetOverrideMinutesCommand;
use Zieren\WYT\Application\Command\SetOverrideSlotsCommand;
use Zieren\WYT\Application\Command\SetRetentionCommand;
use Zieren\WYT\Application\Command\SetUserConfigCommand;
use Zieren\WYT\Application\Command\UnassignDeviceAccountCommand;
use Zieren\WYT\Application\Command\UnlockOverrideCommand;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Application\ValueObject\BudgetName;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\ValueObject\Minutes;
use Zieren\WYT\Application\ValueObject\SiteName;
use Zieren\WYT\Application\ValueObject\SlotExpression;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Security\TokenLevel;
use Zieren\WYT\Infrastructure\Clock\SystemClock;

/** Every write a parent can make, by the name of the console button that makes it. */
final class ActionCatalogue
{
    /** @var array<string, ActionDefinition> */
    private array $actions = [];

    public function __construct(private readonly Clock $clock = new SystemClock())
    {
        $this->registerAlerts();
        $this->registerChildrenAndLimits();
        $this->registerOverrides();
        $this->registerSettings();
        $this->registerClasses();
        $this->registerActivities();
        $this->registerAccessRules();
        $this->registerDevices();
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
        // Today only: the day is the server's, never a field (the service reads the Clock).
        $this->add(new ActionDefinition(
            'grantMinutes',
            TokenLevel::Daily,
            [$user, $limit, new Field('minutes', FieldType::Int)],
            static fn (array $in) => new GrantMinutesCommand($in['userId'], $in['limitId'], $in['minutes'])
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
            static fn (array $in): TokenLevel => $in['duration'] === 'forever' ? TokenLevel::Manage : TokenLevel::Daily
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

    /** Classes of activity, and the rules that put a window or a site in one. */
    private function registerClasses(): void
    {
        $classId = new Field('classId', FieldType::Int);
        $className = new Field('className', FieldType::String);
        $classificationId = new Field('classificationId', FieldType::Int);
        $priority = new Field('priority', FieldType::Int);
        $limitId = new Field('limitId', FieldType::OptionalInt);
        $manage = TokenLevel::Manage;

        $this->add(new ActionDefinition('addClass', $manage, [$className], static fn (array $in) => new AddClassCommand(new ClassName($in['className']))));
        $this->add(new ActionDefinition(
            'renameClass',
            $manage,
            [$classId, $className],
            static fn (array $in) => new RenameClassCommand($in['classId'], new ClassName($in['className']))
        ));
        $this->add(new ActionDefinition('removeClass', $manage, [$classId], static fn (array $in) => new RemoveClassCommand($in['classId'])));
        $this->add(new ActionDefinition(
            'reclassify',
            $manage,
            [new Field('reclassifyFrom', FieldType::Date)],
            static fn (array $in) => new ReclassifyCommand($in['reclassifyFrom'])
        ));
        $this->add(new ActionDefinition(
            'addClassification',
            $manage,
            [$classId, $priority, new Field('regex', FieldType::String)],
            static fn (array $in) => new AddClassificationCommand($in['classId'], $in['priority'], new WindowTitlePattern($in['regex']))
        ));
        $this->add(new ActionDefinition(
            'addSiteRule',
            $manage,
            [$classId, new Field('site', FieldType::String)],
            static fn (array $in) => new AddSiteRuleCommand($in['classId'], new SiteName($in['site']))
        ));
        $this->add(new ActionDefinition(
            'changeClassification',
            $manage,
            [$classificationId, new Field('regex', FieldType::String), $priority],
            static fn (array $in) => new ChangeClassificationCommand($in['classificationId'], new WindowTitlePattern($in['regex']), $in['priority'])
        ));
        $this->add(new ActionDefinition(
            'removeClassification',
            $manage,
            [$classificationId],
            static fn (array $in) => new RemoveClassificationCommand($in['classificationId'])
        ));
        $this->add(new ActionDefinition(
            'addRuleFromTitle',
            $manage,
            [$className, $priority, new Field('title', FieldType::String), $limitId],
            static fn (array $in) => new CreateRuleFromTitleCommand(
                (new ClassName($in['className']))->value,
                $in['priority'],
                $in['title'],
                $in['limitId']
            )
        ));
        $this->add(new ActionDefinition(
            'addRuleFromSuggestion',
            $manage,
            [$className, $priority, new Field('pattern', FieldType::String), $limitId],
            static fn (array $in) => new CreateRuleFromSuggestionCommand(
                new ClassName($in['className']),
                $in['priority'],
                new WindowTitlePattern($in['pattern']),
                $in['limitId']
            )
        ));
        $this->add(new ActionDefinition(
            'blockTitle',
            $manage,
            [new Field('userId', FieldType::String), new Field('title', FieldType::String)],
            static fn (array $in) => new BlockTitleCommand($in['userId'], $in['title'])
        ));
    }

    /** What each class counts against, and its own daily minutes. */
    private function registerActivities(): void
    {
        $classId = new Field('classId', FieldType::Int);
        $limitId = new Field('limitId', FieldType::Int);

        $this->add(new ActionDefinition(
            'setActivityMinutes',
            TokenLevel::Manage,
            [new Field('userId', FieldType::String), $classId, new Field('minutes', FieldType::OptionalInt)],
            static fn (array $in) => new SetActivityMinutesCommand(
                $in['userId'],
                $in['classId'],
                $in['minutes'] === null ? null : new Minutes($in['minutes'])
            )
        ));
        $this->add(new ActionDefinition(
            'addMapping',
            TokenLevel::Manage,
            [$classId, $limitId],
            static fn (array $in) => new AddMappingCommand($in['classId'], $in['limitId'])
        ));
        $this->add(new ActionDefinition(
            'removeMapping',
            TokenLevel::Manage,
            [$classId, $limitId],
            static fn (array $in) => new RemoveMappingCommand($in['classId'], $in['limitId'])
        ));
    }

    /** The block and allow lists of everyone (blank scope) or of one child. */
    private function registerAccessRules(): void
    {
        $scope = new Field('accessScope', FieldType::OptionalString);
        $clock = $this->clock;

        $this->add(new ActionDefinition(
            'addAccessRule',
            TokenLevel::Manage,
            [
                $scope,
                new Field('ruleKind', FieldType::String),
                new Field('ruleMode', FieldType::String),
                new Field('ruleMinutes', FieldType::OptionalInt, 'Required when ruleMode is except, 1 to 1440'),
                new Field('rulePattern', FieldType::String),
            ],
            static function (array $in) use ($clock): Command {
                $until = null;
                if ($in['ruleMode'] === AccessRule::MODE_EXCEPT) {
                    $minutes = $in['ruleMinutes'];
                    if ($minutes === null || $minutes < 1 || $minutes > AccessRule::MAX_EXCEPTION_MINUTES) {
                        throw new \InvalidArgumentException('Choose for how long, between 1 minute and 24 hours.');
                    }
                    $until = $clock->now()->getTimestamp() + $minutes * 60;
                }
                return new AddAccessRuleCommand(
                    $in['accessScope'],
                    new AccessRule($in['ruleKind'], $in['ruleMode'], $in['rulePattern'], $until)
                );
            }
        ));
        $this->add(new ActionDefinition(
            'removeAccessRule',
            TokenLevel::Manage,
            [$scope, new Field('ruleKey', FieldType::String)],
            static fn (array $in) => new RemoveAccessRuleCommand($in['accessScope'], $in['ruleKey'])
        ));
    }

    /** Devices, their accounts, and the history kept: never by a token, except a client update. */
    private function registerDevices(): void
    {
        $device = new Field('deviceId', FieldType::Int);
        $account = new Field('accountId', FieldType::Int);

        $this->add(new ActionDefinition('approveUpdate', TokenLevel::Manage, [$device], static fn (array $in) => new ApproveClientUpdateCommand($in['deviceId'])));
        $this->add(new ActionDefinition('revokeDevice', null, [$device], static fn (array $in) => new RevokeDeviceCommand($in['deviceId'])));
        $this->add(new ActionDefinition(
            'assignAccount',
            null,
            [$account, new Field('userId', FieldType::String)],
            static fn (array $in) => new AssignDeviceAccountCommand($in['accountId'], $in['userId'])
        ));
        $this->add(new ActionDefinition('untrackAccount', null, [$account], static fn (array $in) => new MarkDeviceAccountUntrackedCommand($in['accountId'])));
        $this->add(new ActionDefinition('unassignAccount', null, [$account], static fn (array $in) => new UnassignDeviceAccountCommand($in['accountId'])));
        $this->add(new ActionDefinition(
            'setRetention',
            null,
            [new Field('retentionDays', FieldType::OptionalInt)],
            static fn (array $in) => new SetRetentionCommand($in['retentionDays'])
        ));
        $this->add(new ActionDefinition(
            'prune',
            null,
            [new Field('datePrune', FieldType::Date)],
            static fn (array $in) => new PruneCommand($in['datePrune'])
        ));
    }

    private function add(ActionDefinition $action): void
    {
        $this->actions[$action->name] = $action;
    }
}
