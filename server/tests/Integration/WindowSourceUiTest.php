<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;
use Zieren\WYT\Application\Service\RecordActivityService;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\ValueObject\WindowSource;

/** The window lists show the PC and the program, with its path and the page address in a popup. */
final class WindowSourceUiTest extends WebTestCase
{
    private const PATH = 'C:\\Program Files\\Microsoft\\Edge\\msedge.exe';
    private const URL = 'www.bing.com/search?q=orks';

    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $container = $this->app->getContainer();
        $this->assertNotNull($container);
        $container->get(UserManagementServiceInterface::class)->addUser('kevin');
        $device = $container->get(DeviceRepositoryInterface::class)->add(new Device(null, 'Study PC', null, null, 1));
        $record = $container->get(RecordActivityService::class);
        // Two samples half a minute apart, so the window has some time spent in it.
        foreach ([time() - 40, time() - 10] as $ts) {
            $record->recordAt(
                $ts,
                'kevin',
                '',
                ['orks - Search - Microsoft Edge'],
                ['www.bing.com'],
                (int) $device->id,
                [WindowSource::of('msedge.exe', self::PATH, self::URL)]
            );
        }
    }

    private function body(string $path): string
    {
        return (string) $this->request($this->app, 'GET', $path)->getBody();
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, $from);
        $end = strpos($html, $to, $start + strlen($from));
        $this->assertNotFalse($end, $to);
        return substr($html, $start, $end - $start);
    }

    private function assertShowsThePcAndTheProgram(string $list, string $where): void
    {
        $this->assertStringContainsString('Study PC', $list, $where);
        $this->assertStringContainsString('>msedge.exe</button>', $list, $where);
        $this->assertStringContainsString(self::PATH, $list, $where . ': the popup has the path');
        $this->assertStringContainsString(self::URL, $list, $where . ': and the page address');
    }

    public function testTheDashboardListsShowThePcAndTheProgram(): void
    {
        $html = $this->body('/');

        $this->assertShowsThePcAndTheProgram(
            $this->between($html, 'Recent window titles (last 24 hours)</h3>', 'Apps not sorted yet</h3>'),
            'recent windows'
        );
        $this->assertShowsThePcAndTheProgram(
            $this->between($html, 'Apps not sorted yet</h3>', 'Sites today</h3>'),
            'unsorted apps'
        );
        $this->assertShowsThePcAndTheProgram($this->between($html, 'Sites today</h3>', '</table>'), 'sites');
    }

    /** Text is stored by the byte: a cut must not leave half of an accented letter behind. */
    public function testVeryLongAccentedTextIsCutBetweenLetters(): void
    {
        $record = $this->app->getContainer()?->get(RecordActivityService::class);
        $title = str_repeat('a', 255) . 'ñandú';
        $record->recordAt(
            time() - 5,
            'kevin',
            '',
            [$title],
            [str_repeat('h', 255) . 'ñ'],
            null,
            [WindowSource::of('ñ.exe', str_repeat('ñ', 600), 'a.com/' . str_repeat('ñ', 3000))]
        );

        foreach (['/', '/children/kevin'] as $page) {
            $this->assertSame(200, $this->request($this->app, 'GET', $page)->getStatusCode(), $page);
        }
        $this->assertStringContainsString(str_repeat('a', 255), $this->body('/'));
    }

    public function testTheHistoryShowsTheProgram(): void
    {
        $this->assertShowsThePcAndTheProgram($this->between($this->body('/children/kevin'), 'id="history"', '</section>'), 'history');
    }
}
