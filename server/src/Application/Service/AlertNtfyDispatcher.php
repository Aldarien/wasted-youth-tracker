<?php

namespace Zieren\WYT\Application\Service;

use Psr\Log\LoggerInterface;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Notification\PushMessage;
use Zieren\WYT\Domain\Notification\PushSendException;
use Zieren\WYT\Domain\Notification\PushSender;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Infrastructure\I18n\Preferences;

/**
 * Publishes alerts that were raised but not yet pushed to ntfy. Same shape as the email digest
 * (own per-channel marker, pushed_at, so each channel is independent), but push is one message per
 * alert: at most MAX_PER_RUN individual messages (newest first) and then ONE "N more alerts" line,
 * so an ntfy server that was down does not flood the phone when it comes back. Alerts older than
 * MAX_AGE_SECONDS are never pushed. A failure never throws: it is logged as a warning, the alert
 * stays pending and the next run retries (the run stops at the first failure).
 */
class AlertNtfyDispatcher
{
    public const MAX_AGE_SECONDS = 86400;
    public const MAX_PER_RUN = 10;

    public function __construct(
        private readonly AlertRepositoryInterface $alerts,
        private readonly PushSender $sender,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly int $priority = 3,
        private readonly Preferences $preferences = new Preferences()
    ) {
    }

    /** @return int number of alerts handled (individually or in the summary) */
    public function dispatch(): int
    {
        $now = $this->clock->now()->getTimestamp();
        $pending = $this->alerts->pendingPush($now - self::MAX_AGE_SECONDS, 200); // newest first
        $handled = 0;
        $individual = array_slice($pending, 0, self::MAX_PER_RUN);
        $rest = array_slice($pending, self::MAX_PER_RUN);
        try {
            foreach ($individual as $alert) {
                $this->sender->send(new PushMessage(
                    $this->preferences->t($alert->type->label()),
                    $alert->message,
                    $this->priority,
                    [$alert->type === AlertType::DeviceOffline ? 'electric_plug' : 'warning']
                ));
                $this->alerts->markPushed([(int) $alert->id], $now);
                $handled++;
            }
            if ($rest !== []) {
                $this->sender->send(new PushMessage(
                    'Wasted Youth Tracker',
                    $this->preferences->t('{count} more alerts (see the alerts page)', ['count' => count($rest)]),
                    $this->priority,
                    ['warning']
                ));
                $this->alerts->markPushed(array_map(static fn ($a): int => (int) $a->id, $rest), $now);
                $handled += count($rest);
            }
        } catch (PushSendException $error) {
            $this->logger->warning('ntfy notification failed; alerts stay pending', ['error' => $error->getMessage()]);
        }
        return $handled;
    }
}
