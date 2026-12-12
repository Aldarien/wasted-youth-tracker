<?php

namespace Zieren\WYT\Application\Command;

use InvalidArgumentException;
use Zieren\WYT\Application\Api\Action\ActionCatalogue;

/**
 * The console's forms: the first button of the body, in this order, becomes its command, built by the catalogue.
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
                return $this->catalogue->build($button, $body);
            }
        }

        throw new InvalidArgumentException('No recognized command in request body');
    }
}
