<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\Command\AcknowledgeAlertCommand;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;
use Zieren\WYT\Domain\Alert\AlertRules;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;

/** Parent actions on alerts: dismissing them and editing the rules. */
class AlertCommandHandler
{
    public function __construct(
        private readonly AlertRepositoryInterface $alerts,
        private readonly ConfigRepositoryInterface $config,
        private readonly Clock $clock
    ) {
    }

    public function acknowledge(AcknowledgeAlertCommand $command): void
    {
        $now = $this->clock->now()->getTimestamp();
        if ($command->alertId === null) {
            $this->alerts->acknowledgeAll($now);
        } else {
            $this->alerts->acknowledge($command->alertId, $now);
        }
    }

    public function setRules(SetAlertRulesCommand $command): void
    {
        $rules = new AlertRules($command->limitReached, $command->offlineMinutes, $command->unclassifiedMinutes);
        $this->config->setGlobalConfig(AlertRules::KEY_LIMIT_REACHED, $rules->limitReached ? '1' : '0');
        $this->config->setGlobalConfig(AlertRules::KEY_OFFLINE_MINUTES, (string) $rules->offlineMinutes);
        $this->config->setGlobalConfig(AlertRules::KEY_UNCLASSIFIED_MINUTES, (string) $rules->unclassifiedMinutes);
    }
}
