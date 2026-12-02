<?php

// One-shot maintenance job (run daily from a systemd timer or Kubernetes CronJob):
//   - deletes expired parent sessions (SESSION_DRIVER=database),
//   - prunes activity and old log files older than the retention policy set in the admin UI
//     (or older than --before=YYYY-MM-DD).
// Idempotent. Exit codes: 0 success, 1 failure (message on stderr), 2 usage.

use Psr\Log\LoggerInterface;
use Zieren\WYT\Application\Service\Contract\PruningServiceInterface;
use Zieren\WYT\Application\Service\Contract\RetentionServiceInterface;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\SessionPruningInterface;
use Zieren\WYT\Infrastructure\Http\App;

require_once __DIR__ . '/../bootstrap/composer.php';

$before = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--before=(\d{4}-\d{2}-\d{2})$/', $argument, $matches) === 1) {
        $before = $matches[1];
        continue;
    }
    fwrite(STDERR, "Usage: php bin/prune.php [--before=YYYY-MM-DD]\n");
    exit(2);
}

try {
    $app = App::create(__DIR__ . '/../bootstrap');
    $container = $app->getContainer();
    $clock = $container->get(Clock::class);
    $retention = $container->get(RetentionServiceInterface::class);

    $sessions = $container->get(SessionPruningInterface::class)->deleteExpired();
    echo "Expired sessions deleted: {$sessions}\n";

    if ($before !== null) {
        $cutoff = new DateTimeImmutable($before . ' 00:00:00', $clock->now()->getTimezone());
    } else {
        $cutoff = $retention->getStatus()->nextCutoff;
    }
    if ($cutoff === null) {
        echo "No retention policy configured and no --before given: activity not pruned.\n";
        exit(0);
    }

    $container->get(PruningServiceInterface::class)->prune($cutoff);
    $retention->recordPrune($cutoff);
    echo 'Activity and logs pruned up to ' . $cutoff->format(DATE_ATOM) . "\n";
} catch (Throwable $error) {
    $message = trim(html_entity_decode(strip_tags(str_replace(['</p>', '</li>'], "\n", $error->getMessage()))));
    fwrite(STDERR, 'Prune failed: ' . $message . "\n");
    if (isset($container)) {
        $container->get(LoggerInterface::class)->error('Prune failed', ['exception' => $error]);
    }
    exit(1);
}
