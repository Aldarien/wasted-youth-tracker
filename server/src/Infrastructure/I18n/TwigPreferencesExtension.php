<?php

namespace Zieren\WYT\Infrastructure\I18n;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** `t('Text')`, `ui_language()`, `ui_theme()` and `ui_languages()` for the templates. */
final class TwigPreferencesExtension extends AbstractExtension
{
    public function __construct(private readonly Preferences $preferences)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('t', $this->preferences->t(...)),
            new TwigFunction('ui_language', fn (): string => $this->preferences->language),
            new TwigFunction('ui_theme', fn (): string => $this->preferences->theme),
            new TwigFunction('ui_languages', fn (): array => Preferences::LANGUAGES),
        ];
    }
}
