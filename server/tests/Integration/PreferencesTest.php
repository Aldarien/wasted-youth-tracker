<?php

namespace Zieren\WYT\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Zieren\WYT\Application\Service\Contract\UserManagementServiceInterface;

/** Language and theme of the console: cookies, the browser's language, and the links that set them. */
final class PreferencesTest extends WebTestCase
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

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     * @param array<string, string>|null $form
     */
    private function send(string $path, array $cookies = [], array $headers = [], ?array $form = null): ResponseInterface
    {
        $request = (new ServerRequest($form === null ? 'GET' : 'POST', $path, $headers))->withCookieParams($cookies);
        if ($form !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withParsedBody($form + ['_csrf' => $this->session->csrfToken()]);
        }
        return $this->app->handle($request);
    }

    /** @param array<string, string> $cookies @param array<string, string> $headers */
    private function body(string $path, array $cookies = [], array $headers = []): string
    {
        $response = $this->send($path, $cookies, $headers);
        $this->assertSame(200, $response->getStatusCode(), $path);
        return (string) $response->getBody();
    }

    public function testTheDefaultIsEnglish(): void
    {
        $html = $this->body('/');

        $this->assertStringContainsString('<html lang="en" data-theme="auto">', $html);
        $this->assertStringContainsString("Open kevin's page", $html);
    }

    public function testTheLanguageCookieShowsEveryPageInSpanish(): void
    {
        $spanish = ['wyt_lang' => 'es'];
        $expected = [
            '/' => 'Abrir la página de kevin',
            '/children/kevin' => 'Límites de tiempo',
            '/alerts' => 'No hay alertas pendientes.',
            '/report' => 'Informe semanal',
            '/charts' => 'Comparación entre hijos',
            '/suggestions' => 'No hay sugerencias por ahora',
        ];
        foreach ($expected as $path => $text) {
            $html = $this->body($path, $spanish);
            $this->assertStringContainsString('<html lang="es"', $html, $path);
            $this->assertStringContainsString($text, $html, $path);
        }
    }

    public function testTheBrowsersLanguageIsUsedWithoutACookieAndTheCookieWins(): void
    {
        $browser = ['Accept-Language' => 'es-CL,es;q=0.9,en;q=0.8'];

        $this->assertStringContainsString('Consola de administración', $this->body('/', [], $browser));
        $this->assertStringContainsString('<html lang="en"', $this->body('/', ['wyt_lang' => 'en'], $browser));
    }

    public function testADeviceCanBeAddedInSpanish(): void
    {
        $response = $this->send('/devices', ['wyt_lang' => 'es'], [], ['deviceName' => 'PC de Kevin', 'userId' => 'kevin']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Token de inscripción', (string) $response->getBody());
        $devices = $this->body('/', ['wyt_lang' => 'es']);
        $this->assertStringContainsString('PC de Kevin', $devices);
        $this->assertStringContainsString('pendiente', $devices);
    }

    public function testARefusedFormSaysWhyInSpanish(): void
    {
        $response = $this->send('/', ['wyt_lang' => 'es'], [], [
            'addAccessRule' => '1', 'accessScope' => 'kevin', 'ruleKind' => 'app', 'ruleMode' => 'block', 'rulePattern' => 'run.bat',
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Escribe el nombre del archivo del programa, como spotify.exe.', (string) $response->getBody());
    }

    public function testAChoiceIsStoredInACookieAndThePageIsShownWithoutTheParameter(): void
    {
        $response = $this->send('/?set_theme=dark');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('wyt_theme=dark;', $response->getHeaderLine('Set-Cookie'));

        $response = $this->send('/children/kevin?history=2&set_lang=es');
        $this->assertSame('/children/kevin?history=2', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('wyt_lang=es;', $response->getHeaderLine('Set-Cookie'));
    }

    public function testAnUnknownChoiceSetsNoCookie(): void
    {
        $response = $this->send('/?set_theme=pink');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Set-Cookie'));
    }

    public function testTheThemeFollowsTheCookie(): void
    {
        $this->assertStringContainsString('data-theme="dark"', $this->body('/', ['wyt_theme' => 'dark']));
        $this->assertStringContainsString('data-theme="light"', $this->body('/alerts', ['wyt_theme' => 'light']));
        $this->assertStringContainsString('data-theme="auto"', $this->body('/', ['wyt_theme' => 'pink']));
    }

    public function testTheLanguageIsADropdownInTheFooterOfEveryPage(): void
    {
        foreach (['/', '/children/kevin', '/alerts', '/report', '/charts', '/suggestions'] as $path) {
            $html = $this->body($path);
            $this->assertMatchesRegularExpression(
                '~<footer class="app-footer">\s*<details class="language-menu">.*?href="\?set_lang=es".*?</details>\s*</footer>~s',
                $html,
                $path
            );
            $this->assertSame(1, substr_count($html, 'href="?set_lang=es"'), $path);
        }
    }

    public function testTheThemeChoicesAreNamedIcons(): void
    {
        $html = $this->body('/', ['wyt_theme' => 'dark']);

        foreach (['auto' => 'Auto', 'light' => 'Light', 'dark' => 'Dark'] as $value => $label) {
            $this->assertMatchesRegularExpression(
                '~<a href="\?set_theme=' . $value . '" aria-label="' . $label . '" title="' . $label . '"[^>]*>\s*<svg ~',
                $html
            );
        }
        $this->assertStringContainsString('title="Dark" aria-current="true"', $html);
    }

    public function testSignOutIsANamedIcon(): void
    {
        $this->assertMatchesRegularExpression(
            '~<button type="submit" class="icon-button" aria-label="Sign out" title="Sign out"><svg ~',
            $this->body('/')
        );
    }

    /** Some translated sentences are printed as HTML; the names put into them must not be. */
    public function testANameWithMarkupStaysText(): void
    {
        $this->app->getContainer()?->get(UserManagementServiceInterface::class)->addUser('<i>x');

        foreach (['en', 'es'] as $language) {
            $cookies = ['wyt_lang' => $language];
            $this->assertStringNotContainsString('<i>x', $this->body('/', $cookies));
            $this->assertStringNotContainsString('<i>x', $this->body('/children/%3Ci%3Ex', $cookies));
        }
    }
}
