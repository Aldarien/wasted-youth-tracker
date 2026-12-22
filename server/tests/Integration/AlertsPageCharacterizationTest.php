<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;

/**
 * GET /alerts and GET /alerts/live as they are today, pinned before the pages move onto the parent API:
 * the labels and dates, the buttons of a time request, and how many alerts each answer carries.
 */
final class AlertsPageCharacterizationTest extends PageTestCase
{
    public function testEveryAlertShowsItsDateLabelMessageAndButtons(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $open = $this->raiseAlerts($now);

        $response = $this->request($this->app, 'GET', '/alerts');
        $html = (string) $response->getBody();
        $text = self::text($html);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('When Alert Details', $text);
        $labels = [
            AlertType::TimeRequest->value => 'Time requested',
            AlertType::UnclassifiedSpike->value => 'Unclassified activity',
            AlertType::DeviceOffline->value => 'Device offline',
            AlertType::LimitReached->value => 'Limit reached',
        ];
        $last = -1;
        foreach ($open as $alert) {
            $row = date('Y-m-d H:i', $alert->createdAt) . ' ' . $labels[$alert->type->value] . ' ' . $alert->message;
            $position = strpos($text, $row);
            $this->assertNotFalse($position, $row);
            $this->assertGreaterThan($last, $position, 'newest first');
            $last = $position;
        }
        $this->assertSame(array_keys($labels), array_map(static fn (Alert $a): string => $a->type->value, $open));

        // The time request offers 15, 30 and 60 minutes and "Say no"; the others a dismiss button.
        $request = $open[0];
        foreach ([15, 30, 60] as $minutes) {
            $this->assertMatchesRegularExpression(
                '~<input type="hidden" name="alertId" value="' . $request->id . '">\s*'
                . '<input type="hidden" name="minutes" value="' . $minutes . '">\s*'
                . '<input type="submit" name="approveTimeRequest" value="Give ' . $minutes . ' min">~',
                $html
            );
        }
        $this->assertSame(3, substr_count($html, 'name="approveTimeRequest"'));
        $this->assertSame(1, substr_count($html, '<input type="submit" name="acknowledgeAlert" value="Say no">'));
        $this->assertSame(3, substr_count($html, 'class="icon-button" name="acknowledgeAlert" value="1" aria-label="Dismiss"'));
        $this->assertSame(4, substr_count($html, 'name="acknowledgeAlert"'));
        $this->assertSame(1, substr_count($html, '<input type="submit" name="acknowledgeAllAlerts" value="Dismiss all">'));
        $this->assertSame(substr_count($html, '<form'), substr_count($html, 'name="_csrf"'), 'every form carries the token');
        $this->assertStringContainsString('id="open-alerts"', $html);
    }

    public function testTheRulesFormShowsTheDefaultsAndTheEmailNote(): void
    {
        $this->freezeAtNoon();

        $html = $this->page('/alerts');

        $this->assertStringContainsString('name="limitReached" value="1" checked', $html);
        $this->assertStringContainsString('name="offlineMinutes" min="0" max="10080" value="60"', $html);
        $this->assertStringContainsString('name="unclassifiedMinutes" min="0" max="1440" value="30"', $html);
        $this->assertStringContainsString('name="saveAlertRules" value="1"', $html);
        $this->assertStringContainsString('Email is not configured (see SMTP_* in .env.example); alerts show here only.', self::text($html));
        $this->assertStringContainsString('No open alerts.', $html);
        $this->assertStringNotContainsString('name="acknowledgeAllAlerts"', $html);
    }

    public function testThePageListsTwoHundredAlertsAndTheBannerAndTheCountTwenty(): void
    {
        $now = $this->freezeAtNoon()->getTimestamp();
        $alerts = $this->service(AlertRepositoryInterface::class);
        for ($i = 1; $i <= 205; $i++) {
            $alerts->raise(new Alert(null, AlertType::LimitReached, "k:$i", "alert number $i.", $now - 1000 + $i));
        }

        $page = $this->page('/alerts');
        $live = $this->request($this->app, 'GET', '/alerts/live');
        $answer = json_decode((string) $live->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $console = $this->page('/');

        $this->assertSame(200, substr_count($page, 'name="acknowledgeAlert"'), 'the page lists 200');
        $this->assertStringContainsString('alert number 205.', $page);
        $this->assertStringContainsString('alert number 6.', $page);
        $this->assertStringNotContainsString('alert number 5.', $page);

        $this->assertSame(['count', 'banner', 'list'], array_keys($answer));
        $this->assertSame(20, $answer['count'], 'the header counts 20');
        $this->assertSame(200, substr_count($answer['list'], 'name="acknowledgeAlert"'), 'the live list is the 200 of the page');
        $this->assertSame(3, substr_count($answer['banner'], 'data-alert-id='), 'three toasts');
        $this->assertStringContainsString('and 17 more.', $answer['banner'], 'of the 20 of the banner');
        $this->assertStringContainsString('alert number 205.', $answer['banner']);
        $this->assertStringContainsString('and 17 more.', self::text($console));
        $this->assertSame(3, substr_count($console, 'data-alert-id='));
    }

    public function testTheLiveAnswerIsJsonThatIsNeverCached(): void
    {
        $response = $this->request($this->app, 'GET', '/alerts/live');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $answer = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['count', 'banner', 'list'], array_keys($answer));
        $this->assertSame(0, $answer['count']);
        $this->assertStringNotContainsString('toast', $answer['banner']);
    }
}
