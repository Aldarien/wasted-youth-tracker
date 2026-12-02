<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Zieren\WYT\Application\Report\ChildReport;
use Zieren\WYT\Application\Report\WeeklyReport;
use Zieren\WYT\Application\Report\WeeklyReportMailer;
use Zieren\WYT\Application\Report\WeeklyReportNotifier;
use Zieren\WYT\Application\Report\WeeklyReportQuery;
use Zieren\WYT\Tests\Support\InMemoryPushSender;

final class WeeklyReportNotifierTest extends TestCase
{
    private function report(int $children = 2): WeeklyReport
    {
        $list = [];
        for ($i = 1; $i <= $children; $i++) {
            $list[] = new ChildReport('kid' . $i, 5400 + $i * 60, [['name' => 'Games', 'seconds' => 3600]], []);
        }
        return new WeeklyReport(new DateTimeImmutable('2025-03-05'), new DateTimeImmutable('2025-03-12'), $list);
    }

    private function query(WeeklyReport $report): WeeklyReportQuery
    {
        $q = $this->createMock(WeeklyReportQuery::class);
        $q->method('build')->willReturn($report);
        return $q;
    }

    private function mailer(bool $fails): WeeklyReportMailer
    {
        $m = $this->createMock(WeeklyReportMailer::class);
        if ($fails) {
            $m->method('sendReport')->willThrowException(new \RuntimeException('smtp down'));
        }
        return $m;
    }

    public function testNoChannel(): void
    {
        $n = new WeeklyReportNotifier($this->query($this->report()), null, null, new NullLogger());
        $this->assertFalse($n->hasChannel());
    }

    public function testNtfySummaryIsShortAndPointsToReport(): void
    {
        $push = new InMemoryPushSender();
        $r = (new WeeklyReportNotifier($this->query($this->report()), null, $push, new NullLogger(), 2))->send();
        $this->assertSame(['ntfy'], $r['sent']);
        $m = $push->sent[0];
        $this->assertSame('Weekly report 2025-03-12', $m->title);
        $this->assertSame(2, $m->priority);
        $this->assertStringContainsString('kid1: 1h 31m, top: Games', $m->body);
        $this->assertStringEndsWith('Details: /report', $m->body);
    }

    public function testSummaryIsCappedAndTruncatedCleanly(): void
    {
        $long = str_repeat('Ñ', 120);
        $children = [];
        for ($i = 1; $i <= 20; $i++) {
            $children[] = new ChildReport('kid' . $i, 3600, [['name' => $long, 'seconds' => 1]], []);
        }
        $m = WeeklyReportNotifier::summary(
            new WeeklyReport(new DateTimeImmutable('2025-03-05'), new DateTimeImmutable('2025-03-12'), $children)
        );
        $this->assertLessThanOrEqual(WeeklyReportNotifier::MAX_BODY_BYTES + 30, strlen($m->body));
        $this->assertTrue(mb_check_encoding($m->body, 'UTF-8'));
        $this->assertStringEndsWith('Details: /report', $m->body);
        $this->assertStringContainsString('...', $m->body);
    }

    public function testManyChildrenAreCountedNotListed(): void
    {
        $m = WeeklyReportNotifier::summary($this->report(11));
        $this->assertStringContainsString('+3 more', $m->body);
        $this->assertStringNotContainsString('kid9:', $m->body);
    }

    public function testOneChannelFailingStillSucceeds(): void
    {
        $push = new InMemoryPushSender();
        $r = (new WeeklyReportNotifier($this->query($this->report()), $this->mailer(true), $push, new NullLogger()))->send();
        $this->assertSame(['ntfy'], $r['sent']);
        $this->assertSame(['email' => 'smtp down'], $r['failed']);

        $push->failWith = 'ntfy answered HTTP 503.';
        $r = (new WeeklyReportNotifier($this->query($this->report()), $this->mailer(false), $push, new NullLogger()))->send();
        $this->assertSame(['email'], $r['sent']);
        $this->assertArrayHasKey('ntfy', $r['failed']);
    }

    public function testEveryChannelFailingIsReportedAsNothingSent(): void
    {
        $push = new InMemoryPushSender();
        $push->failWith = 'down';
        $r = (new WeeklyReportNotifier($this->query($this->report()), $this->mailer(true), $push, new NullLogger()))->send();
        $this->assertSame([], $r['sent']);
        $this->assertCount(2, $r['failed']);
    }
}
