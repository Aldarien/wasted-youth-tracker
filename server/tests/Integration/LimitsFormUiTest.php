<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;

/** The limits form of a child's page says what an empty "Daily minutes" really does. */
final class LimitsFormUiTest extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('kevin');
    }

    private function page(): string
    {
        return (string) $this->request($this->app, 'GET', '/children/kevin')->getBody();
    }

    public function testTheTipSaysThatNoMinutesMeansNoTimeUnlessWindowsAreSet(): void
    {
        $html = $this->page();

        $this->assertStringNotContainsString('unlimited', $html);
        $this->assertStringContainsString(
            'Empty means no time at all, unless allowed time windows are set: then only the windows restrict that day.',
            $html
        );
        $this->assertStringContainsString(
            'A weekday value or a one-off change replaces this number, and a weekly cap can leave less.',
            $html
        );
    }

    public function testTheEmptyFieldSaysNoTimeOrThatOnlyTheWindowsCount(): void
    {
        $limits = $this->app->getContainer()?->get(LimitManagementServiceInterface::class);
        $games = $limits->addLimit('kevin', 'Games');

        $this->assertStringContainsString('placeholder="no time"', $this->page());
        $this->assertStringNotContainsString('placeholder="only time windows"', $this->page());

        $limits->setLimitConfig('kevin', $games, 'times', '14:00-16:00');

        $this->assertStringContainsString('placeholder="only time windows"', $this->page());
    }
}
