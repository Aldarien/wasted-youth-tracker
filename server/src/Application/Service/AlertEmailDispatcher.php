<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Notification\EmailMessage;
use Zieren\WYT\Domain\Notification\EmailSender;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Infrastructure\I18n\Preferences;

/**
 * Emails alerts that were raised but not yet sent, as one digest. Never runs inside a client
 * request (SMTP can be slow); bin/evaluate-alerts.php calls it. Alerts older than MAX_AGE_SECONDS
 * are not sent, so enabling email later does not flood the inbox with history.
 */
class AlertEmailDispatcher
{
    public const MAX_AGE_SECONDS = 86400;

    /** @param list<string> $recipients */
    public function __construct(
        private readonly AlertRepositoryInterface $alerts,
        private readonly EmailSender $sender,
        private readonly Clock $clock,
        private readonly array $recipients,
        private readonly Preferences $preferences = new Preferences()
    ) {
    }

    /**
     * @return int number of alerts emailed
     * @throws \Zieren\WYT\Domain\Notification\EmailSendException when the mail server refuses; alerts stay pending
     */
    public function dispatch(): int
    {
        $now = $this->clock->now()->getTimestamp();
        $pending = $this->alerts->pendingEmail($now - self::MAX_AGE_SECONDS);
        if ($pending === []) {
            return 0;
        }
        $lines = array_map(
            fn ($a): string => '[' . $this->preferences->t($a->type->label()) . '] ' . $a->message,
            $pending
        );
        $subject = count($pending) === 1
            ? $this->preferences->t('Wasted Youth Tracker alert: {type}', ['type' => $this->preferences->t($pending[0]->type->label())])
            : $this->preferences->t('Wasted Youth Tracker: {count} alerts', ['count' => count($pending)]);
        $html = '<ul>' . implode('', array_map(
            static fn (string $l): string => '<li>' . htmlspecialchars($l, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>',
            $lines
        )) . '</ul>';
        $this->sender->send(new EmailMessage($this->recipients, $subject, $html, implode("\n", $lines) . "\n"));
        $this->alerts->markEmailed(array_map(static fn ($a): int => (int) $a->id, $pending), $now);
        return count($pending);
    }
}
