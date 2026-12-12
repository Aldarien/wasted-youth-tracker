<?php

namespace Zieren\WYT\Application\Api\Action;

use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\ApproveTimeRequestCommand;
use Zieren\WYT\Application\Command\DismissClientErrorCommand;
use Zieren\WYT\Domain\Security\TokenLevel;

/** Every write a parent can make, by the name of the console button that makes it. */
final class ActionCatalogue
{
    /** @var array<string, ActionDefinition> */
    private array $actions = [];

    public function __construct()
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

    private function add(ActionDefinition $action): void
    {
        $this->actions[$action->name] = $action;
    }
}
