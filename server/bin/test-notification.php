<?php

// Sends one "test" message through every configured notification channel (ntfy, email) and prints
// the result. Use it after setting NTFY_URL / SMTP_* to check the settings from inside the container:
//   podman exec wyt php bin/test-notification.php
// Exit codes: 0 all configured channels worked (or none is configured), 1 at least one failed.

use Zieren\WYT\Domain\Notification\EmailMessage;
use Zieren\WYT\Domain\Notification\EmailSender;
use Zieren\WYT\Domain\Notification\PushMessage;
use Zieren\WYT\Domain\Notification\PushSender;
use Zieren\WYT\Infrastructure\Http\App;
use Zieren\WYT\Infrastructure\Mail\MailSettings;

require_once __DIR__ . '/../bootstrap/composer.php';

try {
    $container = App::create(__DIR__ . '/../bootstrap')->getContainer();
    $mail = $container->get('mail.settings');
    $ntfy = $container->get('ntfy.settings');
} catch (Throwable $error) {
    fwrite(STDERR, 'Configuration error: ' . $error->getMessage() . "\n");
    exit(1);
}

$failed = false;
$text = 'This is a test notification from Wasted Youth Tracker.';
if ($ntfy === null) {
    echo "ntfy: not configured (NTFY_URL unset)\n";
} else {
    try {
        $container->get(PushSender::class)->send(new PushMessage('Test', $text, $ntfy->priority, ['white_check_mark']));
        echo "ntfy: sent\n";
    } catch (Throwable $error) {
        $failed = true;
        echo 'ntfy: FAILED - ' . $error->getMessage() . "\n";
    }
}
if (!$mail instanceof MailSettings) {
    echo "email: not configured (SMTP_HOST, MAIL_FROM, MAIL_TO)\n";
} else {
    try {
        $container->get(EmailSender::class)->send(
            new EmailMessage($mail->to, 'Wasted Youth Tracker: test', '<p>' . $text . '</p>', $text . "\n")
        );
        echo 'email: sent to ' . implode(', ', $mail->to) . "\n";
    } catch (Throwable $error) {
        $failed = true;
        echo 'email: FAILED - ' . $error->getMessage() . "\n";
    }
}
// The weekly report job uses the same channels: confirm its wiring resolves (nothing is sent).
try {
    $notifier = $container->get(\Zieren\WYT\Application\Report\WeeklyReportNotifier::class);
    echo 'weekly report: ' . ($notifier->hasChannel()
        ? "wired to the configured channel(s) above\n"
        : "no channel configured, the job would only log and exit 0 (report at /report)\n");
} catch (Throwable $error) {
    $failed = true;
    echo 'weekly report: FAILED - ' . $error->getMessage() . "\n";
}
exit($failed ? 1 : 0);
