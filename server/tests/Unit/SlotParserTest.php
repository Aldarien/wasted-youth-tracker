<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Domain\Exception\InvalidSlotException;
use Zieren\WYT\Domain\Service\SlotParser;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;

class SlotParserTest extends TestCase
{
    public function testParses24HourSlot(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-09-11 12:00:00'));
        $parser = new SlotParser($clock);
        $slots = $parser->parse('08:00-12:30,14:00-18:00');

        $this->assertCount(2, $slots);
        $this->assertEquals($clock->now()->setTime(8, 0)->getTimestamp(), $slots[0]->from);
        $this->assertEquals($clock->now()->setTime(12, 30)->getTimestamp(), $slots[0]->to);
    }

    public function testParses12HourSlot(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-09-11 12:00:00'));
        $parser = new SlotParser($clock);
        $slots = $parser->parse('8am-12pm');

        $this->assertCount(1, $slots);
        $this->assertEquals($clock->now()->setTime(8, 0)->getTimestamp(), $slots[0]->from);
        $this->assertEquals($clock->now()->setTime(12, 0)->getTimestamp(), $slots[0]->to);
    }

    public function testEndOfDay24IsNextDay(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-09-11 12:00:00'));
        $parser = new SlotParser($clock);
        $slots = $parser->parse('22:00-24:00');

        $this->assertEquals($clock->now()->setTime(22, 0)->getTimestamp(), $slots[0]->from);
        $this->assertEquals($clock->now()->setTime(24, 0)->getTimestamp(), $slots[0]->to);
    }

    public function testThrowsOnInvalidSlot(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-09-11 12:00:00'));
        $parser = new SlotParser($clock);

        $this->expectException(InvalidSlotException::class);
        $parser->parse('not-a-slot');
    }

    public function testThrowsOnOverlappingSlots(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-09-11 12:00:00'));
        $parser = new SlotParser($clock);

        $this->expectException(InvalidSlotException::class);
        $parser->parse('08:00-12:00,09:00-13:00');
    }

    /** @return array<string, array{string, string, int, string}> */
    public static function windowsFromNow(): array
    {
        return [
            'before the usual window' => ['2026-09-11 15:50:00', '17:00-19:00', 15, '15:50-16:05, 17:00-19:00'],
            'the end rounds up to the minute' => ['2026-09-11 15:50:20', '17:00-19:00', 15, '15:50-16:06, 17:00-19:00'],
            'inside a window it is extended' => ['2026-09-11 18:50:00', '17:00-19:00', 30, '17:00-19:20'],
            'touching the next window it joins it' => ['2026-09-11 16:50:00', '17:00-19:00', 10, '16:50-19:00'],
            'it stops at the end of the day' => ['2026-09-11 23:50:00', '17:00-19:00', 60, '17:00-19:00, 23:50-24:00'],
            'after the usual windows' => ['2026-09-11 20:00:00', '17:00-19:00', 15, '17:00-19:00, 20:00-20:15'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('windowsFromNow')]
    public function testOpensAWindowFromNow(string $now, string $spec, int $minutes, string $expected): void
    {
        $parser = new SlotParser(new FrozenClock(new DateTimeImmutable($now)));

        $this->assertSame($expected, $parser->withWindowFromNow($spec, $minutes));
    }
}
