<?php

// One-shot job (run weekly from a systemd timer, Kubernetes CronJob or cron): emails the weekly
// report (time per app group and top sites per child over the last 7 days) to MAIL_TO.
//   --print   print the plain-text report to stdout instead of sending (no SMTP needed)
// Needs SMTP_HOST, MAIL_FROM and MAIL_TO (see .env.example). A failed send exits 1, so the
// scheduler shows the run as failed. Exit codes: 0 success, 1 failure (message on stderr), 2 usage.

use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Zieren\WYT\Application\Report\WeeklyReportMailer;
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
    $report = $container->get(WeeklyReportMailer::class)->send();
    echo 'Weekly report sent for ' . count($report->children) . " child(ren).\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Weekly report failed: ' . $error->getMessage() . "\n");
    if (isset($container)) {
        $container->get(LoggerInterface::class)->error('Weekly report failed', ['exception' => $error]);
    }
    exit(1);
}
