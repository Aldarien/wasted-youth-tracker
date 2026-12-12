<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\RecordActivityService;

/** The pattern builder of an activity: it writes the pattern and shows which recent windows it catches. */
final class PatternPreviewTest extends WebTestCase
{
    private const TITLES = [
        'Portal ALEXIA - Escuela: Microsoft Edge',
        'Alexiaplus',
        'MATEMÁTICA 3 - clase',
        'Papás y niños',
        'Steam',
        'Steam (beta)',
        'C++ Reference',
        '<script>alert(1)</script>',
    ];

    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $this->app->getContainer();
        $container?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $container?->get(RecordActivityService::class)
            ->execute('kevin', '', self::TITLES, array_fill(0, count(self::TITLES), null));
    }

    /** @param array<string, string> $query */
    private function preview(array $query): ResponseInterface
    {
        return $this->request($this->app, 'GET', '/patterns/preview?' . http_build_query($query));
    }

    /** @return list<string> the titles the preview lists, sorted */
    private function caught(string $page): array
    {
        preg_match_all('~<li>(.*?)</li>~s', $page, $matches);
        $titles = array_map(static fn (string $t): string => html_entity_decode($t, ENT_QUOTES | ENT_HTML5), $matches[1]);
        sort($titles);
        return $titles;
    }

    /** @return iterable<string, array{string, string, bool, list<string>}> */
    public static function choices(): iterable
    {
        yield 'contains, any case' => ['contains', 'alexia', false, ['Alexiaplus', 'Portal ALEXIA - Escuela: Microsoft Edge']];
        yield 'whole word' => ['contains', 'alexia', true, ['Portal ALEXIA - Escuela: Microsoft Edge']];
        yield 'several words' => ['contains', ' steam , c++ ', false, ['C++ Reference', 'Steam', 'Steam (beta)']];
        yield 'accented, other case' => ['contains', 'matemática', false, ['MATEMÁTICA 3 - clase']];
        yield 'whole word next to accents' => ['contains', 'papás, niños', true, ['Papás y niños']];
        yield 'part of an accented word is no word' => ['contains', 'pap', true, []];
        yield 'starts with' => ['starts', 'alexia', false, ['Alexiaplus']];
        yield 'ends with' => ['ends', 'edge', false, ['Portal ALEXIA - Escuela: Microsoft Edge']];
        yield 'is exactly' => ['exact', 'steam', false, ['Steam']];
        yield 'symbols are taken literally' => ['contains', '(beta)', false, ['Steam (beta)']];
    }

    /** @param list<string> $expected */
    #[DataProvider('choices')]
    public function testTheBuiltPatternCatchesWhatWasChosen(string $mode, string $words, bool $whole, array $expected): void
    {
        $response = $this->preview(['mode' => $mode, 'words' => $words] + ($whole ? ['whole' => '1'] : []));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expected, $this->caught((string) $response->getBody()));
    }

    public function testThePreviewCarriesThePatternAndCountsTheTitles(): void
    {
        $page = (string) $this->preview(['mode' => 'contains', 'words' => 'steam'])->getBody();

        $this->assertStringContainsString('data-pattern="steam"', $page);
        $this->assertStringContainsString('Matches 2 of 8 window titles from the last 30 days.', $page);
    }

    public function testATypedPatternCanBePreviewedAndTitlesAreEscaped(): void
    {
        $page = (string) $this->preview(['regex' => 'script'])->getBody();

        $this->assertStringContainsString('&lt;script&gt;', $page);
        $this->assertStringNotContainsString('<script>', $page);
    }

    public function testABrokenOrMissingPatternIsRefusedWithAReason(): void
    {
        $broken = $this->preview(['regex' => '*alexia']);
        $empty = $this->preview(['mode' => 'contains', 'words' => ' , ']);

        $this->assertSame(400, $broken->getStatusCode());
        $this->assertStringContainsString('That pattern is not valid', (string) $broken->getBody());
        $this->assertSame(400, $empty->getStatusCode());
    }

    public function testThePreviewIsNeverCachedAndARefusalIsPlainText(): void
    {
        $this->assertSame('no-store', $this->preview(['regex' => 'steam'])->getHeaderLine('Cache-Control'));

        $broken = $this->preview(['regex' => '*alexia']);
        $this->assertSame('text/plain; charset=utf-8', $broken->getHeaderLine('Content-Type'));
        $this->assertSame('', $broken->getHeaderLine('Cache-Control'));
    }

    public function testAParameterThatIsNotTextCountsAsAbsent(): void
    {
        $response = $this->request($this->app, 'GET', '/patterns/preview?mode[]=contains&regex=steam');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['Steam', 'Steam (beta)'], $this->caught((string) $response->getBody()));
    }

    public function testThePreviewNeedsASignedInParent(): void
    {
        $this->session->logout();

        $this->assertNotSame(200, $this->preview(['regex' => 'steam'])->getStatusCode());
    }

    public function testEveryActivityOffersTheBuilder(): void
    {
        $classId = (int) $this->app->getContainer()?->get(ClassManagementServiceInterface::class)->addClass('School');

        $page = (string) $this->request($this->app, 'GET', '/')->getBody();

        $this->assertStringContainsString('id="builder-' . $classId . '"', $page);
        $this->assertStringContainsString('class="builder-preview"', $page);
    }
}
