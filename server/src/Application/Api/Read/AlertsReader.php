<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/** GET /alerts: open alerts and the rules that raise them. */
class AlertsReader
{
    public function __construct(
        private readonly AlertRepositoryInterface $alerts,
        private readonly AlertEvaluator $evaluator,
        private readonly bool $emailConfigured
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $rules = $this->evaluator->rules();

        return [
            'alerts' => array_map(static fn (Alert $alert): array => [
                'id' => $alert->id,
                'type' => $alert->type->value,
                'message' => $alert->message,
                'created_at' => $alert->createdAt,
            ], $this->alerts->unacknowledged(200)),
            'rules' => [
                'limit_reached' => $rules->limitReached,
                'offline_minutes' => $rules->offlineMinutes,
                'unclassified_minutes' => $rules->unclassifiedMinutes,
            ],
            'email_configured' => $this->emailConfigured,
        ];
    }
}
