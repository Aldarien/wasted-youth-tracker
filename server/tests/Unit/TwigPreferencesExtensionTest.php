<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Infrastructure\I18n\Preferences;
use Zieren\WYT\Infrastructure\I18n\TwigPreferencesExtension;

final class TwigPreferencesExtensionTest extends TestCase
{
    private function render(string $template, Preferences $preferences): string
    {
        $twig = new Environment(new ArrayLoader(['t' => $template]));
        $twig->addExtension(new TwigPreferencesExtension($preferences));
        return $twig->render('t');
    }

    public function testAlertLabelIsTheTranslatedLabelOfTheTypeValue(): void
    {
        $spanish = new Preferences('es');
        foreach (AlertType::cases() as $type) {
            $this->assertSame(
                $spanish->t($type->label()),
                $this->render("{{ alert_label('{$type->value}') }}", $spanish)
            );
        }
        $this->assertSame('Limit reached', $this->render("{{ alert_label('limit_reached') }}", new Preferences()));
        $this->assertNotSame('Limit reached', $this->render("{{ alert_label('limit_reached') }}", $spanish));
    }

    public function testAnUnknownTypeIsShownAsItIs(): void
    {
        $this->assertSame('mystery', $this->render("{{ alert_label('mystery') }}", new Preferences()));
    }
}
