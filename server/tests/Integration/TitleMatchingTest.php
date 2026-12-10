<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\RecordActivityService;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Service\TitleMatcher;

/** Window-title patterns are checked and matched by the app, with one engine; the database only keeps them. */
final class TitleMatchingTest extends WebTestCase
{
    private App $app;
    private int $school;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
        $this->school = (int) $this->app->getContainer()?->get(ClassManagementServiceInterface::class)->addClass('School');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function samples(): iterable
    {
        yield 'any case' => ['alexia', 'Portal ALEXIA', true];
        yield 'accented letters in any case' => ['matemática', 'MATEMÁTICA 3', true];
        yield 'one dot is one letter' => ['^ni.os$', 'Niños', true];
        yield 'accented letter in a set' => ['matem[aá]tica', 'Matemática', true];
        yield 'word edge beside an accent' => ['\bpapás\b', 'Papás y niños', true];
        yield 'inline option' => ['(?-i)steam', 'STEAM', false];
        yield 'slashes and tildes are ordinary' => ['a/b~c', 'x a/b~c', true];
        yield 'a title cut inside a letter still matches' => ['caf', "caf\xC3", true];
        yield 'an invalid pattern catches nothing' => ['*alexia', 'alexia', false];
    }

    #[DataProvider('samples')]
    public function testMatching(string $pattern, string $title, bool $expected): void
    {
        $this->assertSame($expected, TitleMatcher::matches($pattern, $title));
    }

    public function testTheCheckSaysWhyAPatternIsInvalid(): void
    {
        $this->assertNull(TitleMatcher::error('minecraft|steam'));
        $this->assertStringContainsString('offset', (string) TitleMatcher::error('*alexia'));
        $this->assertNotNull(TitleMatcher::error("a\x01b"));
    }

    private function addPattern(string $regex): ResponseInterface
    {
        return $this->request($this->app, 'POST', '/', [
            'addClassification' => '1', 'classId' => (string) $this->school, 'priority' => '1', 'regex' => $regex,
        ]);
    }

    private function classOf(string $title): int
    {
        $record = $this->app->getContainer()?->get(RecordActivityService::class);
        return (int) $record?->execute('kevin', '', [$title], [null])[0]->classId;
    }

    public function testRecordedWindowsAreSortedWithAccentsInAnyCase(): void
    {
        $this->addPattern('matemática');

        $this->assertSame($this->school, $this->classOf('MATEMÁTICA 3'));
        $this->assertSame(Defaults::DEFAULT_CLASS_ID, $this->classOf('Steam'));
    }

    public function testASavedPatternThatIsNoLongerValidBreaksNothingAndIsPointedOut(): void
    {
        $this->connection->insert('classification', ['class_id' => $this->school, 'priority' => 5, 're' => '*alexia']);
        $this->addPattern('alexia');

        $this->assertSame($this->school, $this->classOf('Portal Alexia'));
        $this->assertStringContainsString(
            'This pattern is not valid and catches nothing.',
            (string) $this->request($this->app, 'GET', '/')->getBody()
        );
    }

    public function testThePageCanCheckAPatternBeforeSavingIt(): void
    {
        $good = $this->request($this->app, 'GET', '/patterns/check?regex=minecraft%7Csteam');
        $bad = $this->request($this->app, 'GET', '/patterns/check?regex=%2Aalexia');

        $this->assertSame(204, $good->getStatusCode());
        $this->assertSame(400, $bad->getStatusCode());
        $this->assertStringContainsString('offset', (string) $bad->getBody());
        $this->session->logout();
        $this->assertNotSame(204, $this->request($this->app, 'GET', '/patterns/check?regex=a')->getStatusCode());
    }
}
