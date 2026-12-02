<?php

namespace Zieren\WYT\Application\Report;

use Slim\Views\Twig;
use Zieren\WYT\Domain\Notification\EmailMessage;
use Zieren\WYT\Domain\Notification\EmailSender;

/** Renders the weekly report and emails it (bin/send-weekly-report.php). */
class WeeklyReportMailer
{
    /** @param list<string> $recipients */
    public function __construct(
        private readonly WeeklyReportQuery $query,
        private readonly Twig $twig,
        private readonly EmailSender $sender,
        private readonly array $recipients
    ) {
    }

    public function send(): WeeklyReport
    {
        $report = $this->query->build();
        $this->sendReport($report);
        return $report;
    }

    public function sendReport(WeeklyReport $report): void
    {
        $env = $this->twig->getEnvironment();
        $this->sender->send(new EmailMessage(
            $this->recipients,
            'Wasted Youth Tracker weekly report ' . $report->to->format('Y-m-d'),
            $env->render('report-body.twig', ['report' => $report]),
            $env->render('report-email.txt.twig', ['report' => $report])
        ));
    }
}
