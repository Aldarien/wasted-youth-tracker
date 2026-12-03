<?php

namespace Zieren\WYT\Tests\Integration;

/** The logo is in the header and the tab icon of the pages, and the file is there to be served. */
final class BrandingTest extends WebTestCase
{
    public function testTheSignInPageAndTheConsoleShowTheLogo(): void
    {
        $parent = $this->createParent();
        $app = $this->buildApp('session');

        $login = (string) $this->request($app, 'GET', '/login')->getBody();
        $this->assertStringContainsString('<link rel="icon" href="/assets/logo.svg"', $login);
        $this->assertStringContainsString('class="brand-logo" src="/assets/logo.svg"', $login);

        $this->session->login((int) $parent->id);
        $console = (string) $this->request($app, 'GET', '/')->getBody();
        $this->assertStringContainsString('<link rel="icon" href="/assets/logo.svg"', $console);
        $this->assertStringContainsString('class="brand-logo" src="/assets/logo.svg"', $console);
    }

    public function testTheLogoFileIsPublished(): void
    {
        $svg = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/logo.svg');
        $this->assertStringContainsString('<svg', $svg);
    }
}
