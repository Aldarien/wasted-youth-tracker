<?php

namespace Zieren\WYT\Application\Command;

use DateTimeImmutable;
use InvalidArgumentException;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Application\ValueObject\BudgetName;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\ValueObject\Minutes;
use Zieren\WYT\Application\ValueObject\SiteName;
use Zieren\WYT\Application\ValueObject\SlotExpression;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;

final class FormCommandFactory
{
    public function create(array $body): Command
    {
        if (isset($body['addClass'])) {
            return new AddClassCommand(new ClassName($this->requiredString($body, 'className')));
        }
        if (isset($body['renameClass'])) {
            return new RenameClassCommand(
                $this->requiredInt($body, 'classId'),
                new ClassName($this->requiredString($body, 'className'))
            );
        }
        if (isset($body['removeClass'])) {
            return new RemoveClassCommand($this->requiredInt($body, 'classId'));
        }
        if (isset($body['reclassify'])) {
            return new ReclassifyCommand($this->requiredDate($body, 'reclassifyFrom'));
        }
        if (isset($body['addClassification'])) {
            return new AddClassificationCommand(
                $this->requiredInt($body, 'classId'),
                $this->requiredInt($body, 'priority'),
                new WindowTitlePattern($this->requiredString($body, 'regex'))
            );
        }
        if (isset($body['addSiteRule'])) {
            return new AddSiteRuleCommand(
                $this->requiredInt($body, 'classId'),
                new SiteName($this->requiredString($body, 'site'))
            );
        }
        if (isset($body['changeClassification'])) {
            return new ChangeClassificationCommand(
                $this->requiredInt($body, 'classificationId'),
                new WindowTitlePattern($this->requiredString($body, 'regex')),
                $this->requiredInt($body, 'priority')
            );
        }
        if (isset($body['removeClassification'])) {
            return new RemoveClassificationCommand($this->requiredInt($body, 'classificationId'));
        }
        if (isset($body['addLimit'])) {
            return new AddLimitCommand(
                $this->requiredString($body, 'userId'),
                new BudgetName($this->requiredString($body, 'limitName'))
            );
        }
        if (isset($body['renameLimit'])) {
            return new RenameLimitCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredInt($body, 'limitId'),
                new BudgetName($this->requiredString($body, 'limitName'))
            );
        }
        if (isset($body['removeLimit'])) {
            return new RemoveLimitCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredInt($body, 'limitId')
            );
        }
        if (isset($body['setActivityMinutes'])) {
            $minutes = $this->optionalInt($body, 'minutes');
            return new SetActivityMinutesCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredInt($body, 'classId'),
                $minutes === null ? null : new Minutes($minutes)
            );
        }
        if (isset($body['addMapping'])) {
            return new AddMappingCommand(
                $this->requiredInt($body, 'classId'),
                $this->requiredInt($body, 'limitId')
            );
        }
        if (isset($body['removeMapping'])) {
            return new RemoveMappingCommand(
                $this->requiredInt($body, 'classId'),
                $this->requiredInt($body, 'limitId')
            );
        }
        if (isset($body['setLimitConfig'])) {
            return new SetLimitConfigCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredInt($body, 'limitId'),
                $this->requiredString($body, 'configKey'),
                $this->requiredString($body, 'configValue')
            );
        }
        if (isset($body['clearLimitConfig'])) {
            return new ClearLimitConfigCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredInt($body, 'limitId'),
                $this->requiredString($body, 'configKey')
            );
        }
        if (isset($body['setOverrideMinutes'])) {
            return new SetOverrideMinutesCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredString($body, 'overrideDate'),
                $this->requiredInt($body, 'limitId'),
                new Minutes($this->requiredInt($body, 'minutes'))
            );
        }
        if (isset($body['setOverrideSlots'])) {
            return new SetOverrideSlotsCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredString($body, 'overrideDate'),
                $this->requiredInt($body, 'limitId'),
                new SlotExpression($this->requiredString($body, 'slots'))
            );
        }
        if (isset($body['unlockOverride'])) {
            return new UnlockOverrideCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredString($body, 'overrideDate'),
                $this->requiredInt($body, 'limitId')
            );
        }
        if (isset($body['clearOverrides'])) {
            return new ClearOverridesCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredString($body, 'overrideDate'),
                $this->requiredInt($body, 'limitId')
            );
        }
        if (isset($body['setUserConfig'])) {
            return new SetUserConfigCommand(
                $this->requiredString($body, 'selectedUser'),
                $this->requiredString($body, 'configKey'),
                $this->requiredString($body, 'configValue')
            );
        }
        if (isset($body['clearUserConfig'])) {
            return new ClearUserConfigCommand(
                $this->requiredString($body, 'selectedUser'),
                $this->requiredString($body, 'configKey')
            );
        }
        if (isset($body['setGlobalConfig'])) {
            return new SetGlobalConfigCommand(
                $this->requiredString($body, 'configKey'),
                $this->requiredString($body, 'configValue')
            );
        }
        if (isset($body['clearGlobalConfig'])) {
            return new ClearGlobalConfigCommand($this->requiredString($body, 'configKey'));
        }
        if (isset($body['addUser'])) {
            return new AddUserCommand($this->requiredString($body, 'userId'));
        }
        if (isset($body['renameUser'])) {
            return new RenameUserCommand($this->requiredString($body, 'userId'), $this->requiredString($body, 'newName'));
        }
        if (isset($body['dismissClientError'])) {
            return new DismissClientErrorCommand($this->requiredString($body, 'userId'));
        }
        if (isset($body['removeUser'])) {
            return new RemoveUserCommand($this->requiredString($body, 'userId'));
        }
        if (isset($body['addRuleFromTitle'])) {
            return new CreateRuleFromTitleCommand(
                $this->requiredString($body, 'className'),
                $this->requiredInt($body, 'priority'),
                $this->requiredString($body, 'title'),
                $this->optionalInt($body, 'limitId')
            );
        }
        if (isset($body['addRuleFromSuggestion'])) {
            return new CreateRuleFromSuggestionCommand(
                new ClassName($this->requiredString($body, 'className')),
                $this->requiredInt($body, 'priority'),
                new WindowTitlePattern($this->requiredString($body, 'pattern')),
                $this->optionalInt($body, 'limitId')
            );
        }
        if (isset($body['blockTitle'])) {
            return new BlockTitleCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredString($body, 'title')
            );
        }
        if (isset($body['quickBlock'])) {
            return new QuickBlockCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredInt($body, 'limitId'),
                $this->requiredString($body, 'duration')
            );
        }
        if (isset($body['approveUpdate'])) {
            return new ApproveClientUpdateCommand($this->requiredInt($body, 'deviceId'));
        }
        if (isset($body['revokeDevice'])) {
            return new RevokeDeviceCommand($this->requiredInt($body, 'deviceId'));
        }
        if (isset($body['assignAccount'])) {
            return new AssignDeviceAccountCommand(
                $this->requiredInt($body, 'accountId'),
                $this->requiredString($body, 'userId')
            );
        }
        if (isset($body['untrackAccount'])) {
            return new MarkDeviceAccountUntrackedCommand($this->requiredInt($body, 'accountId'));
        }
        if (isset($body['unassignAccount'])) {
            return new UnassignDeviceAccountCommand($this->requiredInt($body, 'accountId'));
        }
        if (isset($body['setRetention'])) {
            return new SetRetentionCommand($this->optionalInt($body, 'retentionDays'));
        }
        if (isset($body['prune'])) {
            return new PruneCommand($this->requiredDate($body, 'datePrune'));
        }
        if (isset($body['addAccessRule'])) {
            $mode = $this->requiredString($body, 'ruleMode');
            $until = null;
            if ($mode === AccessRule::MODE_EXCEPT) {
                $minutes = filter_var($body['ruleMinutes'] ?? null, FILTER_VALIDATE_INT);
                if ($minutes === false || $minutes < 1 || $minutes > AccessRule::MAX_EXCEPTION_MINUTES) {
                    throw new InvalidArgumentException('Choose for how long, between 1 minute and 24 hours.');
                }
                $until = time() + $minutes * 60;
            }
            return new AddAccessRuleCommand(
                $this->accessScope($body),
                new AccessRule(
                    $this->requiredString($body, 'ruleKind'),
                    $mode,
                    $this->requiredString($body, 'rulePattern'),
                    $until
                )
            );
        }
        if (isset($body['removeAccessRule'])) {
            return new RemoveAccessRuleCommand($this->accessScope($body), $this->requiredString($body, 'ruleKey'));
        }

        throw new InvalidArgumentException('No recognized command in request body');
    }

    /** The list an access rule belongs to: a child's id, or null for everyone. */
    private function accessScope(array $body): ?string
    {
        $scope = $body['accessScope'] ?? '';
        return is_string($scope) && trim($scope) !== '' ? trim($scope) : null;
    }

    private function requiredString(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Missing form field: $key");
        }
        return trim($value);
    }

    private function requiredInt(array $body, string $key): int
    {
        $value = $body[$key] ?? null;
        if (is_int($value) || (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false)) {
            return (int) $value;
        }
        throw new InvalidArgumentException("Missing or invalid form field: $key");
    }

    private function optionalInt(array $body, string $key): ?int
    {
        if (!isset($body[$key]) || $body[$key] === '') {
            return null;
        }
        return $this->requiredInt($body, $key);
    }

    private function requiredDate(array $body, string $key): DateTimeImmutable
    {
        $value = $this->requiredString($body, $key);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false) {
            throw new InvalidArgumentException("Invalid date field: $key");
        }
        return $date;
    }
}
