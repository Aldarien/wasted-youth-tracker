<?php

namespace Zieren\WYT\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Command\CreateRuleFromSuggestionCommand;
use Zieren\WYT\Application\Command\FormCommandFactory;
use Zieren\WYT\Application\Query\RuleSuggestionService;
use Zieren\WYT\Application\ValueObject\ClassName;
use Zieren\WYT\Application\ValueObject\WindowTitlePattern;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Infrastructure\Clock\FrozenClock;
use Zieren\WYT\Tests\Support\FakeActivityQueryRepository;

final class RuleSuggestionServiceTest extends TestCase
{
    private FakeActivityQueryRepository $activity;
    private RuleSuggestionService $service;

    protected function setUp(): void
    {
        $this->activity = new FakeActivityQueryRepository();
        $this->service = new RuleSuggestionService(
            new FrozenClock(new DateTimeImmutable('2026-03-10 12:00:00')),
            $this->activity
        );
    }

    #[DataProvider('keys')]
    public function testKeyFor(string $title, ?string $expected): void
    {
        $this->assertSame($expected, RuleSuggestionService::keyFor($title));
    }

    /** @return array<string, array{string, ?string}> */
    public static function keys(): array
    {
        return [
            'last segment names the app' => ['Level 4 - Minecraft', 'Minecraft'],
            'pipe separator' => ['Funny cats | YouTube', 'YouTube'],
            'em dash' => ["Home \u{2014} Roblox", 'Roblox'],
            'first word when no separator' => ['Minecraft 1.20.4', 'Minecraft'],
            'skips leading numbers' => ['2048 Fortnite', 'Fortnite'],
            'too short' => ['A - B', null],
            'empty' => ['', null],
            'hyphen without spaces is not a separator' => ['spider-man', 'spider'],
        ];
    }

    public function testTitlesOfTheSameAppAreGroupedAndRankedByTime(): void
    {
        $this->activity->topUnclassified['kid'] = [
            [600, 'Level 1 - Minecraft', 'x'],
            [900, 'Level 2 - minecraft', 'x'],
            [1000, 'Funny cats - YouTube', 'x'],
        ];
        $this->activity->topUnclassified['sis'] = [[300, 'Server - Minecraft', 'x']];

        $suggestions = $this->service->suggest([new User('kid'), new User('sis')]);

        $this->assertCount(2, $suggestions);
        $this->assertSame('Minecraft', $suggestions[0]->name);
        $this->assertSame(1800, $suggestions[0]->seconds);
        $this->assertSame(3, $suggestions[0]->titleCount);
        $this->assertSame('Level 2 - minecraft', $suggestions[0]->examples[0]);
        $this->assertSame('.*Minecraft.*', $suggestions[0]->pattern);
        $this->assertSame('YouTube', $suggestions[1]->name);
    }

    public function testPatternEscapesRegexMetacharactersAndMatchesItsTitles(): void
    {
        $pattern = RuleSuggestionService::patternFor('C++ Builder (x)');

        $this->assertSame('.*C\+\+ Builder \(x\).*', $pattern);
        $this->assertSame(1, preg_match('/^' . $pattern . '$/', 'Project1 - C++ Builder (x) 12'));
    }

    public function testQueriesTheLastTwoWeeksAndCapsTheList(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->activity->topUnclassified['kid'][] = [100 + $i, "Page - App$i", 'x'];
        }

        $suggestions = $this->service->suggest([new User('kid')]);

        $this->assertCount(RuleSuggestionService::MAX_SUGGESTIONS, $suggestions);
        $call = $this->activity->topUnclassifiedCalls[0];
        $this->assertSame('2026-02-24', $call['from']->format('Y-m-d'));
        $this->assertSame('2026-03-10', $call['to']->format('Y-m-d'));
    }

    public function testNothingToSuggestWhenEverythingIsClassified(): void
    {
        $this->assertSame([], $this->service->suggest([new User('kid')]));
    }

    public function testFormBuildsTheCommandWithTheGivenPattern(): void
    {
        $command = (new FormCommandFactory())->create([
            'addRuleFromSuggestion' => '1', 'className' => ' Minecraft ', 'priority' => '10', 'pattern' => '.*Minecraft.*',
        ]);

        $this->assertInstanceOf(CreateRuleFromSuggestionCommand::class, $command);
        $this->assertSame('Minecraft', $command->className->value);
        $this->assertSame('.*Minecraft.*', $command->pattern->value);
        $this->assertSame(10, $command->priority);
        $this->assertNull($command->limitId);
    }

    public function testInvalidRegexIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreateRuleFromSuggestionCommand(new ClassName('Broken'), 10, new WindowTitlePattern('(unclosed'));
    }
}
