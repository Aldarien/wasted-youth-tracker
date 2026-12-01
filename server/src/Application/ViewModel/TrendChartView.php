<?php

namespace Zieren\WYT\Application\ViewModel;

/**
 * Server-rendered chart model (P4-3): geometry is computed here so the template only prints
 * numbers and escaped text. No script is needed to draw it.
 */
final class TrendChartView
{
    /**
     * @param list<string> $dates oldest first, Y-m-d
     * @param list<array{user: string, color: string, points: string, totalSeconds: int, secondsByDate: array<string, int>}> $series
     * @param list<array{y: float, label: string}> $yTicks
     * @param list<array{x: float, label: string}> $xTicks
     * @param list<array{user: string, color: string, totalSeconds: int, last7Seconds: int, averageSeconds: int, width: float}> $comparison
     */
    public function __construct(
        public readonly int $days,
        public readonly array $dates,
        public readonly array $series,
        public readonly array $yTicks,
        public readonly array $xTicks,
        public readonly array $comparison,
        public readonly int $width,
        public readonly int $height,
        public readonly int $plotLeft,
        public readonly int $plotRight,
        public readonly int $plotTop,
        public readonly int $plotBottom
    ) {
    }
}
