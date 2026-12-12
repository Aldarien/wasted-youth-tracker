<?php

namespace Zieren\WYT\Tests\Integration;

use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;

/** The "Block & allow" tab: lists of sites and programs, per child or for everyone. */
final class AccessRulesUiTest extends WebTestCase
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

    /** The console and kevin's own page: the lists of everyone are on the first, kevin's on the second. */
    private function page(): string
    {
        return $this->index() . (string) $this->request($this->app, 'GET', '/children/kevin')->getBody();
    }

    private function index(): string
    {
        return (string) $this->request($this->app, 'GET', '/')->getBody();
    }

    /** @param array<string, string> $form */
    private function post(array $form): int
    {
        return $this->request($this->app, 'POST', '/', $form)->getStatusCode();
    }

    public function testTheTabListsEveryoneAndEachChild(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('href="/children/kevin"', $this->index());
        $this->assertStringContainsString('Nothing listed yet.', $html);
        $this->assertSame(2, substr_count($html, 'class="access-scope"'), 'everyone and kevin');
    }

    public function testASiteIsAddedNormalizedAndRemoved(): void
    {
        $this->assertSame(303, $this->post([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'block',
            'rulePattern' => 'https://www.YouTube.com/shorts/abc?x=1',
        ]));

        $html = $this->page();
        $this->assertStringContainsString('<code>youtube.com/shorts/abc</code>', $html);
        $this->assertStringContainsString('Blocked site', $html);
        $this->assertSame(1, preg_match('#name="ruleKey" value="(block_site_[0-9a-f]{8})"#', $html, $key));

        $this->assertSame(303, $this->post(['removeAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKey' => $key[1]]));
        // The audit list still names it; only the entry of the list is gone.
        $this->assertStringNotContainsString('<code>youtube.com/shorts/abc</code>', $this->page());
    }

    public function testAnEntryForEveryoneIsStoredGlobally(): void
    {
        $this->assertSame(303, $this->post([
            'addAccessRule' => '1', 'accessScope' => '', 'ruleKind' => 'app', 'ruleMode' => 'allow', 'rulePattern' => 'Calculator',
        ]));

        $html = $this->page();
        $this->assertStringContainsString('<code>calculator.exe</code>', $html);
        $this->assertStringContainsString('Always allowed program', $html);
    }

    public function testABadEntryIsRefusedAndNothingIsStored(): void
    {
        $this->assertSame(400, $this->post([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'block', 'rulePattern' => 'not a site',
        ]));
        $this->assertSame(400, $this->post([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'app', 'ruleMode' => 'block', 'rulePattern' => 'run.bat',
        ]));
        $this->assertStringNotContainsString('<code>not a site', $this->page());
    }

    public function testOnlyAccessEntriesCanBeRemovedThisWay(): void
    {
        $this->post(['setGlobalConfig' => '1', 'configKey' => 'grace_period_seconds', 'configValue' => '45']);

        $this->assertSame(400, $this->post(['removeAccessRule' => '1', 'accessScope' => '', 'ruleKey' => 'grace_period_seconds']));
        $this->assertStringContainsString('grace_period_seconds', $this->page(), 'the setting is still there');
    }

    public function testTheSwitchesAndActionsUseTheNormalConfigForms(): void
    {
        $this->assertSame(303, $this->post([
            'setUserConfig' => '1', 'selectedUser' => 'kevin', 'configKey' => 'time_up_action', 'configValue' => 'logoff',
        ]));
        $this->assertSame(303, $this->post([
            'setUserConfig' => '1', 'selectedUser' => 'kevin', 'configKey' => 'only_allowed_sites', 'configValue' => 'true',
        ]));

        $html = $this->page();
        $this->assertMatchesRegularExpression('#<option value="logoff" selected>log the child off</option>#', $html);
        $this->assertMatchesRegularExpression('~Only allow sites on the allowed list.*?<strong class="switch-value">On</strong>~s', $html);
    }

    public function testATemporaryExceptionIsListedWithItsEndAndExpiresByItself(): void
    {
        $this->assertSame(303, $this->post([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'except',
            'ruleMinutes' => '30', 'rulePattern' => 'youtube.com',
        ]));

        $html = $this->page();
        $this->assertStringContainsString('Allowed for now: site', $html);
        $this->assertMatchesRegularExpression('#<code>youtube.com</code> <small>until \d\d:\d\d</small>#', $html);

        $service = $this->app->getContainer()?->get(\Zieren\WYT\Application\Service\ClientConfigService::class);
        $access = $service->getAccess('kevin');
        $this->assertSame(['youtube.com'], $access['except_sites']);
        $this->assertEqualsWithDelta(time() + 1800, $access['expires_at'], 5);

        $clock = new \Zieren\WYT\Infrastructure\Clock\FrozenClock(new \DateTimeImmutable('@' . (time() + 3600)));
        $later = new \Zieren\WYT\Application\Service\ClientConfigService(
            $this->app->getContainer()?->get(\Zieren\WYT\Domain\Repository\ConfigRepositoryInterface::class),
            $clock
        );
        $this->assertSame([], $later->getAccess('kevin')['except_sites'], 'an hour later it is over');
        $this->assertNull($later->getAccess('kevin')['expires_at']);
    }

    public function testAnExceptionNeedsAReasonableDuration(): void
    {
        $this->assertSame(400, $this->post([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'except',
            'ruleMinutes' => '99999', 'rulePattern' => 'youtube.com',
        ]));
        $this->assertSame(400, $this->post([
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'except',
            'rulePattern' => 'youtube.com',
        ]));
    }

    public function testEachChildCardLinksToTheChildPageAndTheNavigationIsInOnePlace(): void
    {
        $html = $this->index();

        $this->assertStringContainsString("Open kevin's page", $html);
        $this->assertSame(1, substr_count($html, 'href="/report"'), 'one link to the weekly report');
        $this->assertSame(1, substr_count($html, 'href="/alerts"'), 'one link to the alerts');
        $this->assertSame(1, substr_count($html, '<h3>Children</h3>'), 'the dashboard no longer repeats the Children heading');
    }

    public function testTheChildPageHasTheLimitsTheListsAndReturnsToItselfAfterAnAction(): void
    {
        $html = (string) $this->request($this->app, 'GET', '/children/kevin')->getBody();
        $this->assertStringContainsString('<h1>kevin</h1>', $html);
        $this->assertStringContainsString('id="limits"', $html);
        $this->assertStringContainsString('class="access-scope"', $html);
        $this->assertStringContainsString('name="addLimit"', $html);

        $response = $this->request($this->app, 'POST', '/', [
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'block', 'rulePattern' => 'tiktok.com',
        ], true, ['Referer' => 'http://localhost/children/kevin']);
        $this->assertSame('/children/kevin', $response->getHeaderLine('Location'));
    }

    /** The forms on the child page have no action, so a browser posts them to the page itself. */
    public function testAFormPostedToTheChildPageIsHandled(): void
    {
        $response = $this->request($this->app, 'POST', '/children/kevin', [
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'site', 'ruleMode' => 'block', 'rulePattern' => 'tiktok.com',
        ], true, ['Referer' => 'http://localhost/children/kevin']);
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/children/kevin', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('tiktok.com', (string) $this->request($this->app, 'GET', '/children/kevin')->getBody());
    }

    public function testAnUnknownChildIsNotFound(): void
    {
        $this->assertSame(404, $this->request($this->app, 'GET', '/children/nobody')->getStatusCode());
    }
}
