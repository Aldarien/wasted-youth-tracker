<?php

namespace Zieren\WYT\Application\Api\Read;

use Zieren\WYT\Application\Alert\AlertCaps;
use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/** GET /alerts: open alerts and the rules that raise them. */
class AlertsReader
{
    /** @param \Closure(): bool $emailConfigured asked only by read(), so it may throw on an invalid mail setting */
    public function __construct(
        private readonly AlertRepositoryInterface $alerts,
        private readonly AlertEvaluator $evaluator,
        private readonly \Closure $emailConfigured
    ) {
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $rules = $this->evaluator->rules();

        return [
            'alerts' => $this->open(),
            'rules' => [
                'limit_reached' => $rules->limitReached,
                'offline_minutes' => $rules->offlineMinutes,
                'unclassified_minutes' => $rules->unclassifiedMinutes,
            ],
            'email_configured' => ($this->emailConfigured)(),
        ];
    }

    /**
     * @param int|null $limit null and anything above the cap give the cap, anything below one gives one
     * @return list<array{id: ?int, type: string, message: string, created_at: int}>
     */
    public function open(?int $limit = null): array
    {
        $limit = max(1, min($limit ?? AlertCaps::OPEN, AlertCaps::OPEN));

        return array_map(static fn (Alert $alert): array => [
            'id' => $alert->id,
            'type' => $alert->type->value,
            'message' => $alert->message,
            'created_at' => $alert->createdAt,
        ], $this->alerts->unacknowledged($limit));
    }
}
