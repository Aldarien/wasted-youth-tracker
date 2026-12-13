<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\MappingManagementServiceInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/**
 * The Activities tab of GET / as it is today, pinned before it reads through the parent API: which of a child's limits
 * is an activity's own (the daily minutes box), which switches are on, and the Total limit that cannot be switched off
 * for the Default activity. The one-switch-per-limit count is in ConsolePageCharacterizationTest.
 */
final class ActivitiesTabCharacterizationTest extends PageTestCase
{
    public function testTheOwnLimitIsTheLowestCountedLimitWithTheActivitysName(): void
    {
        $this->freezeAtNoon();
        $this->addChild('ana');
        $limits = $this->service(LimitManagementServiceInterface::class);
        $uncounted = $limits->addLimit('ana', 'Games');
        $limits->setLimitConfig('ana', $uncounted, 'minutes_day', '99');
        $counted = $limits->addLimit('ana', 'Games');
        $limits->setLimitConfig('ana', $counted, 'minutes_day', '45');
        $laterCounted = $limits->addLimit('ana', 'Games');
        $limits->setLimitConfig('ana', $laterCounted, 'minutes_day', '7');
        $games = $this->service(ClassManagementServiceInterface::class)->addClass('Games');
        $mappings = $this->service(MappingManagementServiceInterface::class);
        $mappings->addMapping($games, $counted);
        $mappings->addMapping($games, $laterCounted);

        $card = $this->card($this->page('/'), 'Games');

        $this->assertStringContainsString('value="45" aria-label="Daily minutes of ana for Games"', $card, 'not the uncounted 99, not the later 7');
        $this->assertSame(
            [[$uncounted, 'addMapping'], [$counted, 'removeMapping'], [$laterCounted, 'removeMapping']],
            $this->switches($card, 'ana &middot; Games')
        );
    }

    public function testAnActivityWithoutACountedLimitOfItsNameHasNoMinutes(): void
    {
        $this->freezeAtNoon();
        $this->addChild('ana');
        $limits = $this->service(LimitManagementServiceInterface::class);
        $limit = $limits->addLimit('ana', 'Games');
        $limits->setLimitConfig('ana', $limit, 'minutes_day', '99');
        $this->service(ClassManagementServiceInterface::class)->addClass('Games');

        $card = $this->card($this->page('/'), 'Games');

        $this->assertStringContainsString('value="" aria-label="Daily minutes of ana for Games"', $card);
        $this->assertSame([[$limit, 'addMapping']], $this->switches($card, 'ana &middot; Games'));
    }

    public function testOnlyTheDefaultActivityLocksTheTotalLimitAndOnlyWhileItCounts(): void
    {
        $this->freezeAtNoon();
        $this->addChild('ana');
        $this->addChild('ben');
        $classes = $this->service(ClassManagementServiceInterface::class);
        $classes->addClass('Games');
        $video = $classes->addClass('Video');
        $users = $this->service(UserRepositoryInterface::class);
        $anaTotal = (int) $users->findById('ana')?->totalLimitId;
        $this->service(MappingManagementServiceInterface::class)->removeMapping($video, $anaTotal);

        $html = $this->page('/');
        $default = $this->card($html, 'Everything else');
        $games = $this->card($html, 'Games');
        $videoCard = $this->card($html, 'Video');

        $this->assertSame(2, substr_count($default, 'aria-disabled="true"'), 'ana and ben, Total, locked on');
        $this->assertSame(0, substr_count($default, 'name="removeMapping"'));
        $this->assertSame(0, substr_count($games, 'aria-disabled="true"'));
        $this->assertSame([[$anaTotal, 'removeMapping']], $this->switches($games, 'ana &middot; Total'));
        $this->assertSame([[$anaTotal, 'addMapping']], $this->switches($videoCard, 'ana &middot; Total'), 'switched off for Video');
        $this->assertSame(0, substr_count($videoCard, 'aria-disabled="true"'));
    }

    /** One activity card: from its heading to the end of the article. */
    private function card(string $html, string $name): string
    {
        $start = strpos($html, '<h4>' . $name . '</h4>');
        $this->assertNotFalse($start, $name);
        $end = strpos($html, '</article>', $start);
        $this->assertNotFalse($end);
        return substr($html, $start, $end - $start);
    }

    /**
     * The switches labelled so, in order: limit id and the button that would be pressed.
     *
     * @return list<array{int, string}>
     */
    private function switches(string $card, string $label): array
    {
        preg_match_all(
            '~name="limitId" value="(\d+)">\s*<button type="submit" name="(addMapping|removeMapping)"[^>]*>(?:(?!</button>).)*?<span class="switch-text">'
            . preg_quote($label, '~') . '</span>~s',
            $card,
            $found,
            PREG_SET_ORDER
        );
        return array_map(static fn (array $m): array => [(int) $m[1], $m[2]], $found);
    }
}
