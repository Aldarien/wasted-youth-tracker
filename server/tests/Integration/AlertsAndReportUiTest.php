<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

final class AlertsAndReportUiTest extends WebTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = $this->createParent();
        $this->app = $this->buildApp('session');
        $this->session->login((int) $parent->id);
    }

    private function alerts(): AlertRepositoryInterface
    {
        return $this->app->getContainer()?->get(AlertRepositoryInterface::class);
    }

    private function raise(string $message = 'alex used up the time budget "Games" today.'): void
    {
        $this->alerts()->raise(new Alert(null, AlertType::LimitReached, 'k:' . $message, $message, time()));
    }

    public function testBannerShowsOnTheDashboardAndAlertsPageUntilDismissed(): void
    {
        $this->raise();

        $this->assertStringContainsString('used up the time budget', (string) $this->request($this->app, 'GET', '/')->getBody());
        $page = (string) $this->request($this->app, 'GET', '/alerts')->getBody();
        $this->assertStringContainsString('used up the time budget', $page);

        $id = $this->alerts()->unacknowledged()[0]->id;
        $response = $this->request($this->app, 'POST', '/alerts', ['acknowledgeAlert' => '1', 'alertId' => (string) $id]);
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame([], $this->alerts()->unacknowledged());
        $this->assertStringNotContainsString('used up the time budget', (string) $this->request($this->app, 'GET', '/')->getBody());
    }

    public function testAlertsAreShownAsDismissibleToasts(): void
    {
        $this->raise();

        $html = (string) $this->request($this->app, 'GET', '/')->getBody();
        $this->assertStringContainsString('class="toast-stack"', $html);
        $this->assertStringContainsString('class="toast"', $html);
        $this->assertStringContainsString('class="toast-close"', $html);
        $this->assertStringContainsString('href="/alerts"', $html);
        $this->assertStringContainsString('<script src="/assets/js/toasts.js"></script>', $html);
    }

    public function testBannerEscapesMessages(): void
    {
        $this->raise('<script>alert(1)</script>');

        $html = (string) $this->request($this->app, 'GET', '/alerts')->getBody();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function testRulesAreSavedAndValidated(): void
    {
        $ok = $this->request($this->app, 'POST', '/alerts', [
            'saveAlertRules' => '1', 'offlineMinutes' => '15', 'unclassifiedMinutes' => '0',
        ]);
        $this->assertSame(303, $ok->getStatusCode());
        $page = (string) $this->request($this->app, 'GET', '/alerts')->getBody();
        $this->assertStringContainsString('name="offlineMinutes" min="0" max="10080" value="15"', $page);
        $this->assertStringNotContainsString('name="limitReached" value="1" checked', $page);

        $bad = $this->request($this->app, 'POST', '/alerts', [
            'saveAlertRules' => '1', 'offlineMinutes' => '-5', 'unclassifiedMinutes' => '1',
        ]);
        $this->assertSame(400, $bad->getStatusCode());
    }

    public function testAlertPostRequiresCsrfToken(): void
    {
        $this->assertSame(403, $this->request($this->app, 'POST', '/alerts', ['acknowledgeAllAlerts' => '1'], false)->getStatusCode());
    }

    public function testReportPageRendersChildren(): void
    {
        $this->connection->insert('users', ['id' => 'alex']);

        $response = $this->request($this->app, 'GET', '/report');

        $this->assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        $this->assertStringContainsString('Weekly report', $html);
        $this->assertStringContainsString('alex', $html);
    }

    public function testRoutesAreProtectedBySessionAuth(): void
    {
        $this->session->logout();
        foreach (['/report', '/alerts'] as $path) {
            $response = $this->request($this->app, 'GET', $path);
            $this->assertNotSame(200, $response->getStatusCode(), $path);
        }
    }
}
