<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\NullLogger;
use Zieren\WYT\Application\Command\EvaluateAlertsCommand;
use Zieren\WYT\Application\Service\AlertCommandHandler;
use Zieren\WYT\Application\Service\AlertEmailDispatcher;
use Zieren\WYT\Application\Service\AlertEvaluator;
use Zieren\WYT\Application\Command\SetAlertRulesCommand;
use Zieren\WYT\Application\ValueObject\RxResult;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Notification\EmailMessage;
use Zieren\WYT\Domain\Notification\EmailSender;
use Zieren\WYT\Domain\ValueObject\ClassificationResult;
use Zieren\WYT\Domain\ValueObject\TimeLeft;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Persistence\PdoAlertRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoConfigRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoDeviceRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoReportQueryRepository;
use Zieren\WYT\Infrastructure\Persistence\PdoUserRepository;

final class AlertEvaluatorTest extends IntegrationTestCase
{
    private FrozenClock $clock;
    private PdoAlertRepository $alerts;
    private PdoDeviceRepository $devices;
    private PdoConfigRepository $config;
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock(new DateTimeImmutable('2025-03-12 12:00:00', new DateTimeZone('UTC')));
        $this->now = $this->clock->now()->getTimestamp();
        $this->alerts = new PdoAlertRepository($this->connection);
        $this->devices = new PdoDeviceRepository($this->connection);
        $this->config = new PdoConfigRepository($this->connection);
        (new PdoUserRepository($this->connection))->save(new User('alex'));
    }

    private function evaluator(): AlertEvaluator
    {
        return new AlertEvaluator(
            $this->clock,
            $this->alerts,
            $this->config,
            $this->devices,
            new PdoReportQueryRepository($this->connection),
            new NullLogger()
        );
    }

    /** @param int[] $activeLimitIds limits the request's windows count against */
    private function command(int $secondsLeft, array $activeLimitIds = [7], int $classId = 2, bool $locked = false): EvaluateAlertsCommand
    {
        return new EvaluateAlertsCommand('alex', new RxResult(
            [7 => new TimeLeft($locked, $secondsLeft, $this->clock)],
            [7 => 'Games'],
            [new ClassificationResult($classId, $activeLimitIds)]
        ));
    }

    private function enrolledDevice(string $name, int $lastSeenAt): int
    {
        $device = $this->devices->add(new Device(null, $name, null, null, $this->now - 86400 * 30));
        $this->devices->enroll((int) $device->id, 'key-' . $name . str_repeat('A', 20), null, $this->now - 86400 * 30);
        $this->devices->touch((int) $device->id, $lastSeenAt);
        return (int) $device->id;
    }

    public function testLimitReachedRaisesOneAlertPerLimitAndDay(): void
    {
        $evaluator = $this->evaluator();

        $this->assertSame(1, $evaluator->afterRx($this->command(0)));
        $this->assertSame(0, $evaluator->afterRx($this->command(-30)), 'same condition: no second alert');
        $alerts = $this->alerts->unacknowledged();
        $this->assertCount(1, $alerts);
        $this->assertSame(AlertType::LimitReached, $alerts[0]->type);
        $this->assertStringContainsString('Games', $alerts[0]->message);

        $this->clock->advance(86400);
        $this->assertSame(1, $evaluator->afterRx($this->command(0)), 'a new day is a new condition');
    }

    public function testNoLimitAlertWhileTimeRemainsOrTheChildIsIdleOrTheLimitIsLocked(): void
    {
        $evaluator = $this->evaluator();

        $this->assertSame(0, $evaluator->afterRx($this->command(600)));
        $this->assertSame(0, $evaluator->afterRx($this->command(0, [])), 'not using that limit right now');
        $this->assertSame(0, $evaluator->afterRx($this->command(0, [7], 2, true)), 'a parent lock is not "reached"');
        $this->assertSame([], $this->alerts->unacknowledged());
    }

    public function testDismissedAlertIsNotRaisedAgainForTheSameCondition(): void
    {
        $evaluator = $this->evaluator();
        $evaluator->afterRx($this->command(0));
        $this->alerts->acknowledgeAll($this->now);

        $this->assertSame(0, $evaluator->afterRx($this->command(0)));
        $this->assertSame([], $this->alerts->unacknowledged());
    }

    public function testOfflineDeviceRaisesOnePerOutage(): void
    {
        $id = $this->enrolledDevice('Alex PC', $this->now - 7200);
        $evaluator = $this->evaluator();

        $this->assertSame(1, $evaluator->devicesOffline());
        $this->assertSame(0, $evaluator->devicesOffline());

        // The PC comes back and goes silent again later: a new outage.
        $this->devices->touch($id, $this->now);
        $this->assertSame(0, $evaluator->devicesOffline());
        $this->clock->advance(3 * 3600);
        $this->assertSame(1, $evaluator->devicesOffline());
        $this->assertCount(2, $this->alerts->unacknowledged());
    }

    public function testRecentRevokedAndNeverSeenDevicesDoNotAlert(): void
    {
        $this->enrolledDevice('Fresh', $this->now - 600);
        $revoked = $this->enrolledDevice('Gone', $this->now - 86400);
        $this->devices->revoke($revoked, $this->now - 3600);
        $this->devices->add(new Device(null, 'Pending', null, null, $this->now - 86400));

        $this->assertSame(0, $this->evaluator()->devicesOffline());
    }

    public function testUnclassifiedSpikeNeedsTheThresholdAndRaisesOncePerDay(): void
    {
        $this->connection->insert('activity', [
            'user' => 'alex', 'seq' => 1, 'from_ts' => $this->now - 3600, 'to_ts' => $this->now - 1200,
            'class_id' => 1, 'title' => 'Mystery', 'hostname' => null,
        ]);
        $evaluator = $this->evaluator();

        $this->assertSame(0, $evaluator->afterRx($this->command(600, [], 2)), 'no unclassified window in this request');
        $this->assertSame(1, $evaluator->afterRx($this->command(600, [], 1)), '40 minutes >= 30');
        $this->assertSame(0, $evaluator->afterRx($this->command(600, [], 1)));
        $this->assertSame(AlertType::UnclassifiedSpike, $this->alerts->unacknowledged()[0]->type);
    }

    public function testRulesCanSwitchEveryConditionOff(): void
    {
        $this->enrolledDevice('Alex PC', $this->now - 7200);
        (new AlertCommandHandler($this->alerts, $this->config, $this->clock))->setRules(new SetAlertRulesCommand(false, 0, 0));
        $evaluator = $this->evaluator();

        $this->assertSame(0, $evaluator->afterRx($this->command(0)));
        $this->assertSame(0, $evaluator->afterRx($this->command(0, [], 1)));
        $this->assertSame([], $this->alerts->unacknowledged());
    }

    public function testEmailDigestIsSentOnceAndOldAlertsAreSkipped(): void
    {
        $evaluator = $this->evaluator();
        $evaluator->afterRx($this->command(0));
        $this->connection->insert('alerts', [
            'type' => 'device_offline', 'condition_key' => 'offline:99:1', 'message' => 'ancient',
            'created_at' => $this->now - 3 * 86400,
        ]);
        $sender = new class implements EmailSender {
            /** @var list<EmailMessage> */
            public array $sent = [];

            public function send(EmailMessage $message): void
            {
                $this->sent[] = $message;
            }
        };
        $dispatcher = new AlertEmailDispatcher($this->alerts, $sender, $this->clock, ['mum@example.com']);

        $this->assertSame(1, $dispatcher->dispatch());
        $this->assertSame(0, $dispatcher->dispatch());
        $this->assertCount(1, $sender->sent);
        $this->assertStringContainsString('Games', $sender->sent[0]->textBody);
        $this->assertStringNotContainsString('ancient', $sender->sent[0]->textBody);
    }

    public function testFailedEmailLeavesAlertsPending(): void
    {
        $this->evaluator()->afterRx($this->command(0));
        $sender = new class implements EmailSender {
            public function send(EmailMessage $message): void
            {
                throw new \Zieren\WYT\Domain\Notification\EmailSendException('down');
            }
        };
        $dispatcher = new AlertEmailDispatcher($this->alerts, $sender, $this->clock, ['mum@example.com']);

        try {
            $dispatcher->dispatch();
            $this->fail('expected the failure to surface');
        } catch (\Zieren\WYT\Domain\Notification\EmailSendException) {
        }
        $this->assertCount(1, $this->alerts->pendingEmail($this->now - 86400));
    }
}
