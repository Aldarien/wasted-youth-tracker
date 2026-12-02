<?php

// One-shot job (run every 5-15 minutes from a systemd timer, Kubernetes CronJob or cron):
//   - raises "device offline" alerts (with every PC silent no /v1/rx arrives to trigger them),
//   - emails alerts that were raised but not yet sent, as one digest, when email is configured
//     (SMTP_HOST, MAIL_FROM, MAIL_TO),
//   - publishes new alerts to ntfy, when NTFY_URL is set (max 10 messages per run, then one summary).
// Without either channel alerts only show in the UI. Channels are independent: each keeps its own
// "already sent" marker and a failing ntfy server never affects evaluation or email.
// Idempotent: a condition raises one alert and an alert is sent once per channel.
// Exit codes: 0 success, 1 failure (message on stderr; email failures included).

use Psr\Log\LoggerInterface;
use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Application\Service\AlertNotificationRunner;
use Zieren\WYT\Infrastructure\Http\App;

require_once __DIR__ . '/../bootstrap/composer.php';

try {
    $app = App::create(__DIR__ . '/../bootstrap');
    $container = $app->getContainer();
    $raised = $container->get(AlertEvaluator::class)->devicesOffline();
    echo "New device-offline alerts: {$raised}\n";
    if ($container->get('mail.settings') === null && $container->get('ntfy.settings') === null) {
        echo "No notification channel configured: alerts are shown in the UI only.\n";
        exit(0);
    }
    $result = $container->get(AlertNotificationRunner::class)->run();
    if ($result['emailed'] !== null) {
        echo "Alerts emailed: {$result['emailed']}\n";
    }
    if ($result['pushed'] !== null) {
        echo "Alerts sent to ntfy: {$result['pushed']}\n";
    }
    if ($result['emailError'] !== null) {
        throw $result['emailError'];
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Alert evaluation failed: ' . $error->getMessage() . "\n");
    if (isset($container)) {
        $container->get(LoggerInterface::class)->error('Alert evaluation failed', ['exception' => $error]);
    }
    exit(1);
}
