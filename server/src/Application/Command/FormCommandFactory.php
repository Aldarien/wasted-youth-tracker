<?php

namespace Zieren\WYT\Application\Command;

use DateTimeImmutable;
use InvalidArgumentException;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;
use Zieren\WYT\Application\ValueObject\AccessRule;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\ValueObject\Minutes;
use Zieren\WYT\Application\ValueObject\SiteName;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;

/**
 * The console's forms: the first button of the body, in this order, becomes its command. An action in the
 * catalogue is built by the catalogue; the rest are still read here.
 */
final class FormCommandFactory
{
    private const BUTTONS = [
        'addClass', 'renameClass', 'removeClass', 'reclassify', 'addClassification', 'addSiteRule',
        'changeClassification', 'removeClassification', 'addLimit', 'renameLimit', 'removeLimit',
        'setActivityMinutes', 'addMapping', 'removeMapping', 'setLimitConfig', 'clearLimitConfig',
        'setOverrideMinutes', 'setOverrideSlots', 'unlockOverride', 'clearOverrides', 'setUserConfig',
        'clearUserConfig', 'setGlobalConfig', 'clearGlobalConfig', 'addUser', 'renameUser',
        'dismissClientError', 'removeUser', 'addRuleFromTitle', 'addRuleFromSuggestion', 'blockTitle',
        'quickBlock', 'approveUpdate', 'revokeDevice', 'assignAccount', 'untrackAccount', 'unassignAccount',
        'setRetention', 'prune', 'addAccessRule', 'removeAccessRule',
    ];

    public function __construct(private readonly ActionCatalogue $catalogue = new ActionCatalogue())
    {
    }

    public function create(array $body): Command
    {
        foreach (self::BUTTONS as $button) {
            if (isset($body[$button])) {
                return $this->catalogue->find($button) !== null
                    ? $this->catalogue->build($button, $body)
                    : $this->read($button, $body);
            }
        }

        throw new InvalidArgumentException('No recognized command in request body');
    }

    /** An action that is not in the catalogue yet. */
    private function read(string $button, array $body): Command
    {
        return match ($button) {
            'addClass' => new AddClassCommand(new ClassName($this->requiredString($body, 'className'))),
            'renameClass' => new RenameClassCommand(
                $this->requiredInt($body, 'classId'),
                new ClassName($this->requiredString($body, 'className'))
            ),
            'removeClass' => new RemoveClassCommand($this->requiredInt($body, 'classId')),
            'reclassify' => new ReclassifyCommand($this->requiredDate($body, 'reclassifyFrom')),
            'addClassification' => new AddClassificationCommand(
                $this->requiredInt($body, 'classId'),
                $this->requiredInt($body, 'priority'),
                new WindowTitlePattern($this->requiredString($body, 'regex'))
            ),
            'addSiteRule' => new AddSiteRuleCommand(
                $this->requiredInt($body, 'classId'),
                new SiteName($this->requiredString($body, 'site'))
            ),
            'changeClassification' => new ChangeClassificationCommand(
                $this->requiredInt($body, 'classificationId'),
                new WindowTitlePattern($this->requiredString($body, 'regex')),
                $this->requiredInt($body, 'priority')
            ),
            'removeClassification' => new RemoveClassificationCommand($this->requiredInt($body, 'classificationId')),
            'setActivityMinutes' => $this->setActivityMinutes($body),
            'addMapping' => new AddMappingCommand(
                $this->requiredInt($body, 'classId'),
                $this->requiredInt($body, 'limitId')
            ),
            'removeMapping' => new RemoveMappingCommand(
                $this->requiredInt($body, 'classId'),
                $this->requiredInt($body, 'limitId')
            ),
            'addRuleFromTitle' => new CreateRuleFromTitleCommand(
                $this->requiredString($body, 'className'),
                $this->requiredInt($body, 'priority'),
                $this->requiredString($body, 'title'),
                $this->optionalInt($body, 'limitId')
            ),
            'addRuleFromSuggestion' => new CreateRuleFromSuggestionCommand(
                new ClassName($this->requiredString($body, 'className')),
                $this->requiredInt($body, 'priority'),
                new WindowTitlePattern($this->requiredString($body, 'pattern')),
                $this->optionalInt($body, 'limitId')
            ),
            'blockTitle' => new BlockTitleCommand(
                $this->requiredString($body, 'userId'),
                $this->requiredString($body, 'title')
            ),
            'approveUpdate' => new ApproveClientUpdateCommand($this->requiredInt($body, 'deviceId')),
            'revokeDevice' => new RevokeDeviceCommand($this->requiredInt($body, 'deviceId')),
            'assignAccount' => new AssignDeviceAccountCommand(
                $this->requiredInt($body, 'accountId'),
                $this->requiredString($body, 'userId')
            ),
            'untrackAccount' => new MarkDeviceAccountUntrackedCommand($this->requiredInt($body, 'accountId')),
            'unassignAccount' => new UnassignDeviceAccountCommand($this->requiredInt($body, 'accountId')),
            'setRetention' => new SetRetentionCommand($this->optionalInt($body, 'retentionDays')),
            'prune' => new PruneCommand($this->requiredDate($body, 'datePrune')),
            'addAccessRule' => $this->addAccessRule($body),
            'removeAccessRule' => new RemoveAccessRuleCommand($this->accessScope($body), $this->requiredString($body, 'ruleKey')),
            default => throw new InvalidArgumentException('No recognized command in request body'),
        };
    }

    private function setActivityMinutes(array $body): Command
    {
        $minutes = $this->optionalInt($body, 'minutes');
        return new SetActivityMinutesCommand(
            $this->requiredString($body, 'userId'),
            $this->requiredInt($body, 'classId'),
            $minutes === null ? null : new Minutes($minutes)
        );
    }

    private function addAccessRule(array $body): Command
    {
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
