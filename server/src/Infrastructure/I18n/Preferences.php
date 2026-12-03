<?php

namespace Zieren\WYT\Infrastructure\I18n;

/**
 * How the console looks to the person using it: language and theme. Set per request by
 * PreferencesMiddleware; command line runs (weekly report, alerts) keep the default language.
 */
final class Preferences
{
    /** Code => the language's own name. */
    public const LANGUAGES = ['en' => 'English', 'es' => 'Español'];
    public const THEMES = ['auto', 'light', 'dark'];

    public string $theme = 'auto';
    public string $language;
    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(public readonly string $defaultLanguage = 'en')
    {
        $this->language = $defaultLanguage;
    }

    /**
     * The text in the current language; the English text is the key, so a missing translation
     * shows English. `{name}` places are filled from $params.
     *
     * @param array<string, scalar|null> $params
     */
    public function t(string $text, array $params = []): string
    {
        if ($this->language !== 'en') {
            $text = $this->catalog($this->language)[$text] ?? $text;
        }
        $replace = [];
        foreach ($params as $name => $value) {
            $replace['{' . $name . '}'] = (string) $value;
        }
        return strtr($text, $replace);
    }

    /** @return array<string, string> */
    public function catalog(string $language): array
    {
        if (!isset($this->catalogs[$language])) {
            $file = __DIR__ . '/lang/' . basename($language) . '.php';
            $this->catalogs[$language] = is_file($file) ? require $file : [];
        }
        return $this->catalogs[$language];
    }
}
