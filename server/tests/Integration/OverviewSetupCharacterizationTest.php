<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

/**
 * What GET / does with the first-run wizard and the Needs attention block beyond ConsolePageCharacterizationTest,
 * pinned before they are read from the parent API: the wizard follows the first child only, each step has its state,
 * the error text is escaped, and the rows come child by child with the unsorted apps after them.
 */
final class OverviewSetupCharacterizationTest extends PageTestCase
{
    private function setTotal(string $child, string $minutes): int
    {
        $total = (int) $this->service(UserRepositoryInterface::class)->findById($child)?->totalLimitId;
        $this->service(LimitManagementServiceInterface::class)->setLimitConfig($child, $total, 'minutes_day', $minutes);
        return $total;
    }

    public function testEachStepOfTheWizardHasItsStateAndOnlyTheFirstChildCounts(): void
    {
        $this->freezeAtNoon();

        $empty = $this->page('/');
        $this->assertMatchesRegularExpression('~<li class="active">\s*<span>1</span>~', $empty);
        $this->assertMatchesRegularExpression('~<li class="">\s*<span>2</span>~', $empty);
        $this->assertMatchesRegularExpression('~<li class="">\s*<span>3</span>~', $empty);

        $this->addChild('ana');
        $this->addChild('ben');
        $benTotal = $this->setTotal('ben', '90');
        $this->assertNotSame(0, $benTotal);
        $second = $this->page('/');
        $this->assertMatchesRegularExpression('~<li class="done">\s*<span>1</span>~', $second);
        $this->assertMatchesRegularExpression('~<li class="active">\s*<span>2</span>~', $second);
        $this->assertMatchesRegularExpression('~<li class="">\s*<span>3</span>~', $second);
        $this->assertStringContainsString('<input type="hidden" name="userId" value="ana">', $second, 'the first child asks for the limit, not ben who has one');

        $this->setTotal('ana', '0');
        $done = $this->page('/');
        $this->assertStringNotContainsString('Get started', $done, 'zero minutes is a limit that was set');
    }

    public function testTheNeedsAttentionRowsComeChildByChildAndTheErrorTextIsEscaped(): void
    {
        $this->richConsole();
        $users = $this->service(UserRepositoryInterface::class);
        $users->updateLastError('ana', 'Ana <b>broke</b> & "left"');
        $users->updateLastError('ben', 'Ben broke');

        $section = $this->section($this->page('/'));

        preg_match_all('~<li\b.*?</li>~s', $section, $items);
        $this->assertSame(
            [
                'ana reported an error: Ana <b>broke</b> & "left"',
                "ana's Games limit is locked.",
                'ben reported an error: Ben broke',
            ],
            array_slice(array_map(self::text(...), $items[0]), 0, 3)
        );
        $this->assertStringContainsString('<code>Ana &lt;b&gt;broke&lt;/b&gt; &amp; &quot;left&quot;</code>', $section);
        $this->assertSame(2, substr_count($section, 'name="dismissClientError"'));
        $this->assertStringContainsString('<input type="hidden" name="userId" value="ben">', $section);
        $this->assertStringContainsString('aria-label="Dismiss the error of ben"', $section);
    }

    public function testNeedsAttentionIsAnEmptyListOnAFreshInstall(): void
    {
        $this->freezeAtNoon();

        $section = $this->section($this->page('/'));

        $this->assertStringContainsString('Needs attention', self::text($section));
        $this->assertStringNotContainsString('<li', $section);
    }

    private function section(string $html): string
    {
        $start = strpos($html, '<section class="needs-attention">');
        $this->assertNotFalse($start);
        $end = strpos($html, '</section>', $start);
        $this->assertNotFalse($end);
        return substr($html, $start, $end - $start);
    }
}
