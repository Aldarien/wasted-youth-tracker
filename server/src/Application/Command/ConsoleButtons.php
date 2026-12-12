<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;

/** The buttons of the console, in the order they are looked for: the only actions a console form may name. */
final class ConsoleButtons
{
    /** What a request that presses none of the buttons is told (the page answers 400 with it). */
    public const NO_COMMAND = 'No recognized command in request body';

    public const LIST = [
        'addClass', 'renameClass', 'removeClass', 'reclassify', 'addClassification', 'addSiteRule',
        'changeClassification', 'removeClassification', 'addLimit', 'renameLimit', 'removeLimit',
        'setActivityMinutes', 'addMapping', 'removeMapping', 'setLimitConfig', 'clearLimitConfig',
        'setOverrideMinutes', 'setOverrideSlots', 'unlockOverride', 'clearOverrides', 'setUserConfig',
        'clearUserConfig', 'setGlobalConfig', 'clearGlobalConfig', 'addUser', 'renameUser',
        'dismissClientError', 'removeUser', 'addRuleFromTitle', 'addRuleFromSuggestion', 'blockTitle',
        'quickBlock', 'approveUpdate', 'revokeDevice', 'assignAccount', 'untrackAccount', 'unassignAccount',
        'setRetention', 'prune', 'addAccessRule', 'removeAccessRule',
    ];

    /**
     * @param array<array-key, mixed> $body
     * @throws InvalidArgumentException when the body presses none of them
     */
    public static function firstOf(array $body): string
    {
        foreach (self::LIST as $button) {
            if (isset($body[$button])) {
                return $button;
            }
        }

        throw new InvalidArgumentException(self::NO_COMMAND);
    }
}
