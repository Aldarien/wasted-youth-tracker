<?php

namespace Zieren\WYT\Infrastructure\I18n;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Zieren\WYT\Domain\Alert\AlertType;

/** `t('Text')`, `alert_label('time_request')`, `ui_language()`, `ui_theme()` and `ui_languages()` for the templates. */
final class TwigPreferencesExtension extends AbstractExtension
{
    public function __construct(private readonly Preferences $preferences)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('t', $this->preferences->t(...)),
            // The API gives an alert's type as its value; the words for it are the page's business.
            new TwigFunction('alert_label', fn (string $type): string => AlertType::tryFrom($type) === null
                ? $type
                : $this->preferences->t(AlertType::from($type)->label())),
            new TwigFunction('ui_language', fn (): string => $this->preferences->language),
            new TwigFunction('ui_theme', fn (): string => $this->preferences->theme),
            new TwigFunction('ui_languages', fn (): array => Preferences::LANGUAGES),
        ];
    }
}
