<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\ViewModel\ConsoleActivitiesPresenter;
use Zieren\WYT\Domain\Entity\User;

/** The switches and own minutes of the Activities tab, from the API answer and from the rows without the API: the same. */
final class ConsoleActivitiesPresenterTest extends TestCase
{
    /** @return User[] */
    private static function users(): array
    {
        return [new User('ana', 1), new User('ben', 3)];
    }

    /** @return array<string, mixed> */
    private static function answer(): array
    {
        $entry = static fn (int $id, string $child, string $name, ?int $minutes, bool $counted, bool $own): array => [
            'limit_id' => $id, 'child' => $child, 'name' => $name, 'minutes_day' => $minutes, 'counted' => $counted, 'own' => $own,
        ];
        return ['activities' => [
            ['id' => 1, 'name' => 'Default', 'patterns' => [], 'limits' => [
                $entry(1, 'ana', 'Total', 120, true, false), $entry(2, 'ana', 'Games', 10, false, false), $entry(3, 'ben', 'Total', null, true, false),
            ]],
            ['id' => 2, 'name' => 'Games', 'patterns' => [], 'limits' => [
                $entry(1, 'ana', 'Total', 120, true, false), $entry(2, 'ana', 'Games', 10, true, true), $entry(3, 'ben', 'Total', null, false, false),
            ]],
        ]];
    }

    public function testEveryLimitBecomesASwitchAndTheTotalIsMarked(): void
    {
        $view = (new ConsoleActivitiesPresenter())->activities(self::answer(), self::users());

        $this->assertSame(
            [
                ['child' => 'ana', 'limitId' => 1, 'name' => 'Total', 'counted' => true, 'isTotal' => true],
                ['child' => 'ana', 'limitId' => 2, 'name' => 'Games', 'counted' => true, 'isTotal' => false],
                ['child' => 'ben', 'limitId' => 3, 'name' => 'Total', 'counted' => false, 'isTotal' => true],
            ],
            $view['activityLimits'][2]
        );
        $this->assertCount(3, $view['activityLimits'][1]);
    }

    public function testTheMinutesAreThoseOfTheOwnLimitAsTextOrNull(): void
    {
        $view = (new ConsoleActivitiesPresenter())->activities(self::answer(), self::users());

        $this->assertSame([1 => ['ana' => null, 'ben' => null], 2 => ['ana' => '10', 'ben' => null]], $view['activityMinutes']);
    }

    public function testOnlyTheCountedTotalLimitOfTheDefaultActivityIsLocked(): void
    {
        $view = (new ConsoleActivitiesPresenter())->activities(self::answer(), self::users());

        // Class 1 counts ana's Total (limit 1) and ben's Total (limit 3); class 2 counts ana's Total too but is not the Default.
        $this->assertSame([1 => [1, 3], 2 => []], $view['activityLocked']);
    }

    public function testWithoutTheApiTheRowsGiveTheSameView(): void
    {
        $limits = [
            'ana' => [1 => ['name' => 'Total', 'is_total' => true, 'minutes_day' => '120'], 2 => ['name' => 'Games', 'is_total' => false, 'minutes_day' => '10']],
            'ben' => [3 => ['name' => 'Total', 'is_total' => true]],
        ];

        $view = (new ConsoleActivitiesPresenter())->fromRows([1 => 'Default', 2 => 'Games'], self::users(), $limits, [1 => [1, 3], 2 => [1, 2]]);

        $this->assertSame((new ConsoleActivitiesPresenter())->activities(self::answer(), self::users()), $view);
    }
}
