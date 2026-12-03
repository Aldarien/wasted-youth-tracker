<?php

namespace Zieren\WYT\Infrastructure\I18n;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Language: the `wyt_lang` cookie, else the configured default (APP_LANGUAGE), else what the
 * browser asks for. Theme: the `wyt_theme` cookie. `?set_lang=es` or `?set_theme=dark` on a page
 * stores the choice and redirects back to the page without it.
 */
final class PreferencesMiddleware implements MiddlewareInterface
{
    private const ONE_YEAR = 31536000;

    public function __construct(
        private readonly Preferences $preferences,
        private readonly bool $languageConfigured
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        if ($request->getMethod() === 'GET' && (isset($query['set_lang']) || isset($query['set_theme']))) {
            return $this->store($request, $query);
        }

        $cookies = $request->getCookieParams();
        $language = $cookies['wyt_lang'] ?? null;
        if (!is_string($language) || !isset(Preferences::LANGUAGES[$language])) {
            $language = $this->languageConfigured
                ? $this->preferences->defaultLanguage
                : $this->fromBrowser($request->getHeaderLine('Accept-Language'));
        }
        $theme = $cookies['wyt_theme'] ?? null;
        // Set on every request: the object lives as long as the process may serve requests.
        $this->preferences->language = $language;
        $this->preferences->theme = in_array($theme, Preferences::THEMES, true) ? $theme : 'auto';

        return $this->translateRefusal($handler->handle($request));
    }

    /**
     * The forms say why they refused something in a plain-text body (the exception's message).
     * A message the catalog knows word for word is translated here, so the actions, value objects
     * and handlers that write them need no language; anything else stays in English.
     */
    private function translateRefusal(ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() < 400 || !str_starts_with($response->getHeaderLine('Content-Type'), 'text/plain')) {
            return $response;
        }
        $message = (string) $response->getBody();
        $translated = $this->preferences->t($message);
        return $translated === $message ? $response : $response->withBody(Stream::create($translated));
    }

    /** The first language of the header that is offered, else the default. */
    private function fromBrowser(string $header): string
    {
        foreach (explode(',', $header) as $part) {
            $code = strtolower(substr(trim($part), 0, 2));
            if (isset(Preferences::LANGUAGES[$code])) {
                return $code;
            }
        }
        return $this->preferences->defaultLanguage;
    }

    /** @param array<array-key, mixed> $query */
    private function store(ServerRequestInterface $request, array $query): ResponseInterface
    {
        $response = new Response(303);
        $choices = [
            'set_lang' => ['wyt_lang', array_keys(Preferences::LANGUAGES)],
            'set_theme' => ['wyt_theme', Preferences::THEMES],
        ];
        foreach ($choices as $parameter => [$cookie, $allowed]) {
            if (isset($query[$parameter]) && in_array($query[$parameter], $allowed, true)) {
                $response = $response->withAddedHeader('Set-Cookie', sprintf(
                    '%s=%s; Path=/; Max-Age=%d; SameSite=Lax; HttpOnly',
                    $cookie,
                    $query[$parameter],
                    self::ONE_YEAR
                ));
            }
            unset($query[$parameter]);
        }
        // Only a path of our own: a leading "//" would name another host.
        $path = '/' . ltrim($request->getUri()->getPath(), '/');
        $rest = http_build_query($query);
        return $response->withHeader('Location', $path . ($rest === '' ? '' : '?' . $rest));
    }
}
