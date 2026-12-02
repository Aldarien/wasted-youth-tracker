<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\AbstractLogger;
use Zieren\WYT\Application\Service\AlertEmailDispatcher;
use Zieren\WYT\Application\Service\AlertNotificationRunner;
use Zieren\WYT\Application\Service\AlertNtfyDispatcher;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Notification\EmailMessage;
use Zieren\WYT\Domain\Notification\EmailSendException;
use Zieren\WYT\Domain\Notification\EmailSender;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\PdoAlertRepository;
use Zieren\WYT\Tests\Support\InMemoryPushSender;

final class AlertNtfyDispatcherTest extends IntegrationTestCase
{
    private FrozenClock $clock;
    private PdoAlertRepository $alerts;
    private InMemoryPushSender $push;
    private int $now;
    private \ArrayObject $logged;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock(new DateTimeImmutable('2025-03-12 12:00:00', new DateTimeZone('UTC')));
        $this->now = $this->clock->now()->getTimestamp();
        $this->alerts = new PdoAlertRepository($this->connection);
        $this->push = new InMemoryPushSender();
        $this->logged = new \ArrayObject();
    }

    private function dispatcher(): AlertNtfyDispatcher
    {
        $log = new class ($this->logged) extends AbstractLogger {
            public function __construct(private readonly \ArrayObject $lines)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message . ' ' . json_encode($context);
            }
        };
        return new AlertNtfyDispatcher($this->alerts, $this->push, $this->clock, $log, 4);
    }

    private function raise(string $key, string $message = 'Alex: Games limit reached', int $age = 0): void
    {
        $this->alerts->raise(new Alert(null, AlertType::LimitReached, $key, $message, $this->now - $age));
    }

    public function testColumnExistsAndInitializeIsRepeatable(): void
    {
        $this->initializer->initialize();
        $this->initializer->initialize();
        $row = $this->connection->queryFirstRow(
            "SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = 'alerts' AND COLUMN_NAME = 'pushed_at'"
        );
        $this->assertNotNull($row);
    }

    public function testEachAlertIsPushedOnceWithMessageAndPriority(): void
    {
        $this->raise('a');
        $d = $this->dispatcher();
        $this->assertSame(1, $d->dispatch());
        $this->assertSame(0, $d->dispatch());
        $this->assertCount(1, $this->push->sent);
        $m = $this->push->sent[0];
        $this->assertSame('Limit reached', $m->title);
        $this->assertSame('Alex: Games limit reached', $m->body);
        $this->assertSame(4, $m->priority);
    }

    public function testFailureLeavesAlertPendingLogsWarningAndRetries(): void
    {
        $this->raise('a');
        $this->push->failWith = 'ntfy answered HTTP 503.';
        $this->assertSame(0, $this->dispatcher()->dispatch());
        $this->assertCount(1, $this->alerts->pendingPush($this->now - 86400));
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('warning', $this->logged[0]);

        $this->push->failWith = null;
        $this->assertSame(1, $this->dispatcher()->dispatch());
        $this->assertSame([], $this->alerts->pendingPush($this->now - 86400));
    }

    public function testCapsAtTenNewestFirstThenOneSummary(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            $this->raise('k' . $i, 'alert ' . $i, 1000 - $i); // higher i = newer
        }
        $this->assertSame(14, $this->dispatcher()->dispatch());
        $this->assertCount(11, $this->push->sent);
        $this->assertSame('alert 14', $this->push->sent[0]->body);
        $this->assertSame('alert 5', $this->push->sent[9]->body);
        $this->assertStringContainsString('4 more alerts', $this->push->sent[10]->body);
        $this->assertSame(0, $this->dispatcher()->dispatch());
    }

    public function testOldAlertsAreNotPushed(): void
    {
        $this->raise('old', 'ancient', 3 * 86400);
        $this->assertSame(0, $this->dispatcher()->dispatch());
        $this->assertSame([], $this->push->sent);
    }

    public function testLogsOnlyTheFailureMessage(): void
    {
        $this->raise('a');
        $this->push->failWith = 'ntfy answered HTTP 401.';
        $this->dispatcher()->dispatch();
        $this->assertStringContainsString('HTTP 401', $this->logged[0]);
        $this->assertStringNotContainsString('Bearer', (string) $this->logged[0]);
    }

    public function testChannelsAreIndependent(): void
    {
        $this->raise('a');
        $email = new class implements EmailSender {
            public int $count = 0;

            public function send(EmailMessage $message): void
            {
                $this->count++;
            }
        };
        $mailer = new AlertEmailDispatcher($this->alerts, $email, $this->clock, ['mum@example.com']);

        // ntfy only: the email marker stays untouched
        $r = (new AlertNotificationRunner(null, $this->dispatcher()))->run();
        $this->assertSame([null, 1], [$r['emailed'], $r['pushed']]);
        $this->assertCount(1, $this->alerts->pendingEmail($this->now - 86400));

        // email only afterwards: sends, and ntfy is not re-sent
        $r = (new AlertNotificationRunner($mailer, null))->run();
        $this->assertSame([1, null], [$r['emailed'], $r['pushed']]);
        $this->assertSame(1, $email->count);
        $this->assertCount(1, $this->push->sent);

        // neither
        $r = (new AlertNotificationRunner(null, null))->run();
        $this->assertSame([null, null], [$r['emailed'], $r['pushed']]);
    }

    public function testEmailFailureDoesNotStopPushAndPushFailureDoesNotHideEmail(): void
    {
        $this->raise('a');
        $bad = new class implements EmailSender {
            public function send(EmailMessage $message): void
            {
                throw new EmailSendException('smtp down');
            }
        };
        $r = (new AlertNotificationRunner(
            new AlertEmailDispatcher($this->alerts, $bad, $this->clock, ['mum@example.com']),
            $this->dispatcher()
        ))->run();
        $this->assertSame(1, $r['pushed']);
        $this->assertInstanceOf(EmailSendException::class, $r['emailError']);

        $this->raise('b');
        $this->push->failWith = 'down';
        $good = new class implements EmailSender {
            public function send(EmailMessage $message): void
            {
            }
        };
        $r = (new AlertNotificationRunner(
            new AlertEmailDispatcher($this->alerts, $good, $this->clock, ['mum@example.com']),
            $this->dispatcher()
        ))->run();
        $this->assertSame(0, $r['pushed']);
        $this->assertSame(2, $r['emailed']);
        $this->assertNull($r['emailError']);
    }
}
