<?php

// One-shot job (run weekly from a systemd timer, Kubernetes CronJob or cron): emails the weekly
// report (time per app group and top sites per child over the last 7 days) to MAIL_TO.
//   --print   print the plain-text report to stdout instead of sending (no SMTP needed)
// and/or sends a short summary to ntfy (NTFY_URL). Channels are independent: the job succeeds when
// at least one configured channel succeeded and exits 1 only when every configured channel failed.
// With no channel configured (no SMTP_HOST/MAIL_FROM/MAIL_TO, no NTFY_URL) it logs one info line
// and exits 0: the report is always at /report. Exit codes: 0 success, 1 failure (message on
// stderr), 2 usage.

use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Report\WeeklyReportNotifier;
use Zieren\WYT\Application\Report\WeeklyReportQuery;
use Zieren\WYT\Infrastructure\Http\App;

require_once __DIR__ . '/../bootstrap/composer.php';

$print = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--print') {
        $print = true;
        continue;
    }
    fwrite(STDERR, "Usage: php bin/send-weekly-report.php [--print]\n");
    exit(2);
}

try {
    $app = App::create(__DIR__ . '/../bootstrap');
    $container = $app->getContainer();
    if ($print) {
        $report = $container->get(WeeklyReportQuery::class)->build();
        echo $container->get(Twig::class)->getEnvironment()->render('report-email.txt.twig', ['report' => $report]);
        exit(0);
    }
    $notifier = $container->get(WeeklyReportNotifier::class);
    if (!$notifier->hasChannel()) {
        $message = 'no notification channel configured, nothing sent; the report is at /report';
        echo ucfirst($message) . ".\n";
        $container->get(LoggerInterface::class)->info('Weekly report: ' . $message);
        exit(0);
    }
    $result = $notifier->send();
    foreach ($result['failed'] as $channel => $reason) {
        fwrite(STDERR, "Weekly report via {$channel} failed: {$reason}\n");
    }
    if ($result['sent'] === []) {
        throw new RuntimeException('every configured channel failed');
    }
    echo 'Weekly report sent for ' . count($result['report']->children)
        . ' child(ren) via ' . implode(' and ', $result['sent']) . ".\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Weekly report failed: ' . $error->getMessage() . "\n");
    if (isset($container)) {
        $container->get(LoggerInterface::class)->error('Weekly report failed', ['exception' => $error]);
    }
    exit(1);
}
