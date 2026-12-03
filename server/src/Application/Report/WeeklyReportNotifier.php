<?php

namespace Zieren\WYT\Application\Report;

use Psr\Log\LoggerInterface;
use Zieren\WYT\Domain\Notification\PushMessage;
use Zieren\WYT\Domain\Notification\PushSender;
use Zieren\WYT\Infrastructure\I18n\Preferences;

/**
 * Delivers the weekly report through every configured channel (email, ntfy), independently: one
 * channel failing does not stop the other. The ntfy message is a short summary (one line per
 * child), never the full report. bin/send-weekly-report.php decides the exit code from the result.
 */
class WeeklyReportNotifier
{
    /** Stays far below ntfy's 4096-byte message limit. */
    public const MAX_BODY_BYTES = 1000;
    public const MAX_CHILDREN = 8;

    public function __construct(
        private readonly WeeklyReportQuery $query,
        private readonly ?WeeklyReportMailer $mailer,
        private readonly ?PushSender $push,
        private readonly LoggerInterface $logger,
        private readonly int $priority = 3,
        private readonly Preferences $preferences = new Preferences()
    ) {
    }

    public function hasChannel(): bool
    {
        return $this->mailer !== null || $this->push !== null;
    }

    /**
     * @return array{report: WeeklyReport, sent: list<string>, failed: array<string, string>}
     */
    public function send(): array
    {
        $report = $this->query->build();
        $sent = [];
        $failed = [];
        if ($this->mailer !== null) {
            try {
                $this->mailer->sendReport($report);
                $sent[] = 'email';
            } catch (\Throwable $e) {
                $failed['email'] = $e->getMessage();
            }
        }
        if ($this->push !== null) {
            try {
                $this->push->send(self::summary($report, $this->priority, $this->preferences));
                $sent[] = 'ntfy';
            } catch (\Throwable $e) {
                $failed['ntfy'] = $e->getMessage();
            }
        }
        foreach ($failed as $channel => $message) {
            $this->logger->warning('Weekly report: ' . $channel . ' failed', ['error' => $message]);
        }
        return ['report' => $report, 'sent' => $sent, 'failed' => $failed];
    }

    public static function summary(
        WeeklyReport $report,
        int $priority = 3,
        Preferences $preferences = new Preferences()
    ): PushMessage {
        $lines = [];
        foreach (array_slice($report->children, 0, self::MAX_CHILDREN) as $child) {
            $top = $child->byClass[0]['name'] ?? null;
            if ($top === 'Default') {
                $top = $preferences->t('Default');
            }
            $lines[] = $child->userId . ': ' . self::duration($child->activeSeconds)
                . ($top !== null ? $preferences->t(', top: {activity}', ['activity' => $top]) : '');
        }
        if ($lines === []) {
            $lines[] = $preferences->t('No activity recorded.');
        }
        $extra = count($report->children) - self::MAX_CHILDREN;
        if ($extra > 0) {
            $lines[] = $preferences->t('+{count} more', ['count' => $extra]);
        }
        $lines[] = $preferences->t('Details: /report');
        $body = '';
        foreach ($lines as $i => $line) {
            $next = $body . ($body === '' ? '' : "\n") . $line;
            if (strlen($next) > self::MAX_BODY_BYTES) {
                // Drop whole lines (keeping the last one, the report path) instead of cutting mid-word.
                $body .= "\n...\n" . end($lines);
                break;
            }
            $body = $next;
        }
        return new PushMessage(
            $preferences->t('Weekly report {date}', ['date' => $report->to->format('Y-m-d')]),
            mb_strcut($body, 0, self::MAX_BODY_BYTES + 20, 'UTF-8'),
            $priority,
            ['bar_chart']
        );
    }

    private static function duration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        return intdiv($minutes, 60) . 'h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . 'm';
    }
}
