<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Query\ActivityExportService;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Infrastructure\Http\GeneratorStream;
use Zieren\WYT\Tests\Support\FakeActivityHistoryRepository;

final class ActivityExportServiceTest extends TestCase
{
    private FakeActivityHistoryRepository $history;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->history = new FakeActivityHistoryRepository();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-03-10 12:00:00'));
    }

    private function ts(string $when): int
    {
        return (new DateTimeImmutable($when))->getTimestamp();
    }

    /** @return list<string> */
    private function lines(int $pageSize = 1000, array $users = ['kid'], int $days = 30): array
    {
        $service = new ActivityExportService($this->clock, $this->history, $pageSize);
        return iterator_to_array($service->lines($users, $days), false);
    }

    #[DataProvider('injectionProvider')]
    public function testLeadingFormulaCharactersAreNeutralised(string $input, string $expected): void
    {
        $this->assertSame($expected, ActivityExportService::cell($input));
    }

    /** @return array<string, array{string, string}> */
    public static function injectionProvider(): array
    {
        return [
            'equals' => ['=HYPERLINK("x")', '"\'=HYPERLINK(""x"")"'],
            'plus' => ['+1+1', "'+1+1"],
            'minus' => ['-2', "'-2"],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'tab' => ["\tcmd", "'\tcmd"],
            'plain' => ['Minecraft', 'Minecraft'],
            'inner sign is kept' => ['a=b', 'a=b'],
            'empty' => ['', ''],
            'comma is quoted' => ['a,b', '"a,b"'],
            'quote is doubled' => ['say "hi"', '"say ""hi"""'],
            'newline is quoted' => ["a\nb", "\"a\nb\""],
        ];
    }

    public function testHeaderIsAlwaysFirst(): void
    {
        $lines = $this->lines();

        $this->assertSame(["child,start,end,seconds,app_group,title,site\r\n"], $lines);
    }

    public function testRowsAreFormattedAndTitlesAreEscaped(): void
    {
        $this->history->add('kid', $this->ts('2026-03-10 10:00:00'), $this->ts('2026-03-10 10:01:30'), '=cmd|\' /C calc\'!A0', 'Games', 'example.com');

        $lines = $this->lines();

        $this->assertCount(2, $lines);
        $this->assertSame("kid,2026-03-10 10:00:00,2026-03-10 10:01:30,90,Games,'=cmd|' /C calc'!A0,example.com\r\n", $lines[1]);
    }

    public function testRowsOutsideTheWindowAreSkipped(): void
    {
        $this->history->add('kid', $this->ts('2026-01-01 10:00:00'), $this->ts('2026-01-01 10:10:00'));

        $this->assertCount(1, $this->lines());
    }

    public function testPagingYieldsEveryRowExactlyOnceEvenWithTiedTimestamps(): void
    {
        $start = $this->ts('2026-03-10 09:00:00');
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $title) {
            $this->history->add('kid', $start, $start + 60, $title);
        }
        $this->history->add('kid', $start + 120, $start + 180, 'f');

        $lines = $this->lines(2);

        $this->assertCount(7, $lines);
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_map(static fn (string $l): string => explode(',', $l)[5], array_slice($lines, 1)));
        $this->assertGreaterThan(2, $this->history->pageCalls);
    }

    public function testSeveralChildrenAreExportedInOrder(): void
    {
        $this->history->add('kid', $this->ts('2026-03-10 09:00:00'), $this->ts('2026-03-10 09:05:00'));
        $this->history->add('sis', $this->ts('2026-03-10 09:00:00'), $this->ts('2026-03-10 09:05:00'));

        $lines = $this->lines(1000, ['kid', 'sis']);

        $this->assertStringStartsWith('kid,', $lines[1]);
        $this->assertStringStartsWith('sis,', $lines[2]);
    }

    public function testGeneratorStreamPullsLazilyAndReadsEverything(): void
    {
        $pulled = 0;
        $generator = (static function () use (&$pulled) {
            foreach (['aaa', 'bbb', 'ccc'] as $chunk) {
                $pulled++;
                yield $chunk;
            }
        })();
        $stream = new GeneratorStream($generator);

        $this->assertSame('aa', $stream->read(2));
        $this->assertLessThan(3, $pulled, 'not all chunks were produced up front');
        $this->assertFalse($stream->eof());
        $this->assertSame('abbbccc', $stream->getContents());
        $this->assertTrue($stream->eof());
        $this->assertSame(9, $stream->tell());
    }
}
