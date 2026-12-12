<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Service\ActivityLimit;

final class ActivityLimitTest extends TestCase
{
    public function testTheTotalWithTheSameNameIsSkipped(): void
    {
        $limits = [
            1 => ['name' => 'Games', 'is_total' => true],
            2 => ['name' => 'Games', 'is_total' => false],
        ];

        $this->assertSame(2, ActivityLimit::own('Games', $limits, [1, 2]));
        $this->assertSame(2, ActivityLimit::named('Games', $limits));
        $this->assertNull(ActivityLimit::own('Games', [1 => $limits[1]], [1]));
        $this->assertNull(ActivityLimit::named('Games', [1 => $limits[1]]));
    }

    public function testAnUncountedLimitIsFoundByNamedOnly(): void
    {
        $limits = [5 => ['name' => 'Games', 'is_total' => false]];

        $this->assertNull(ActivityLimit::own('Games', $limits, []));
        $this->assertNull(ActivityLimit::own('Games', $limits, [9]));
        $this->assertSame(5, ActivityLimit::named('Games', $limits));
    }

    public function testOfTwoCountedMatchesTheLowerIdWins(): void
    {
        $limits = [
            7 => ['name' => 'Games', 'is_total' => false],
            3 => ['name' => 'Games', 'is_total' => false],
            4 => ['name' => 'Games', 'is_total' => false],
        ];

        $this->assertSame(3, ActivityLimit::own('Games', $limits, [7, 4, 3]));
        $this->assertSame(4, ActivityLimit::own('Games', $limits, [7, 4]));
        $this->assertSame(3, ActivityLimit::named('Games', $limits));
    }

    public function testANameDifferingInCaseDoesNotMatch(): void
    {
        $limits = [2 => ['name' => 'games', 'is_total' => false]];

        $this->assertNull(ActivityLimit::own('Games', $limits, [2]));
        $this->assertNull(ActivityLimit::named('Games', $limits));
    }

    public function testNoMatchIsNull(): void
    {
        $this->assertNull(ActivityLimit::own('Games', [], []));
        $this->assertNull(ActivityLimit::named('Games', [2 => ['name' => 'Other', 'is_total' => false]]));
    }

    public function testANonAsciiNameMatchesExactly(): void
    {
        $limits = [2 => ['name' => 'Música', 'is_total' => false]];

        $this->assertSame(2, ActivityLimit::own('Música', $limits, [2]));
    }

    public function testEveryLimitIsListedWithWhetherItCountsAndWhetherItIsTheOwn(): void
    {
        $limits = [
            1 => ['name' => 'Total', 'is_total' => true],
            4 => ['name' => 'Games', 'is_total' => false],
            6 => ['name' => 'Games', 'is_total' => false],
            9 => ['name' => 'Play', 'is_total' => false],
        ];

        $this->assertSame(
            [
                ['limit_id' => 1, 'counted' => true, 'own' => false],
                ['limit_id' => 4, 'counted' => false, 'own' => false],
                ['limit_id' => 6, 'counted' => true, 'own' => true],
                ['limit_id' => 9, 'counted' => false, 'own' => false],
            ],
            ActivityLimit::entries('Games', $limits, [1, 6])
        );
        $this->assertSame([], ActivityLimit::entries('Games', [], [1]));
    }
}
