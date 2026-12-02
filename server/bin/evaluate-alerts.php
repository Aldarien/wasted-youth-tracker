<?php

// One-shot job (run every 5-15 minutes from a systemd timer, Kubernetes CronJob or cron):
//   - raises "device offline" alerts (with every PC silent no /v1/rx arrives to trigger them),
//   - emails alerts that were raised but not yet sent, as one digest, when email is configured
//     (SMTP_HOST, MAIL_FROM, MAIL_TO). Without email configuration alerts only show in the UI.
// Idempotent: a condition raises one alert and an alert is emailed once.
// Exit codes: 0 success, 1 failure (message on stderr).

use Psr\Log\LoggerInterface;
use Zieren\WYT\Application\Service\AlertEmailDispatcher;
use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Infrastructure\Http\App;

require_once __DIR__ . '/../bootstrap/composer.php';

try {
    $app = App::create(__DIR__ . '/../bootstrap');
    $container = $app->getContainer();
    $raised = $container->get(AlertEvaluator::class)->devicesOffline();
    echo "New device-offline alerts: {$raised}\n";
    if ($container->get('mail.settings') === null) {
        echo "Email not configured: alerts are shown in the UI only.\n";
        exit(0);
    }
    $sent = $container->get(AlertEmailDispatcher::class)->dispatch();
    echo "Alerts emailed: {$sent}\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Alert evaluation failed: ' . $error->getMessage() . "\n");
    if (isset($container)) {
        $container->get(LoggerInterface::class)->error('Alert evaluation failed', ['exception' => $error]);
    }
    exit(1);
}
