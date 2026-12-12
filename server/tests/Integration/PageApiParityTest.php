<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Alert\AlertType;

/**
 * A console page and the parent API say the same thing about the same data. One rich fixture, one signed-in
 * session parent for the pages and one read token for the API; each row compares the SHARED FACTS only (ids,
 * names, order, counts, seconds), never whole structures: the page formats, translates and draws, the API gives
 * raw facts. For the pages that have no public builder yet the page side is read from the rendered HTML.
 * `/` and `/children/{id}` get their rows when they move onto the readers.
 */
final class PageApiParityTest extends PageTestCase
{
    public function testAlertsPageAndApiListTheSameAlertsRulesAndEmailState(): void
    {
        $this->override('mail.settings', new \stdClass()); // anything but null: email is set up
        $fixture = $this->richConsole();
        $this->raiseAlerts($fixture['now']);

        $api = $this->get('/alerts');
        $html = $this->page('/alerts');
        $text = self::text($html);
        $live = json_decode((string) $this->request($this->app, 'GET', '/alerts/live')->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(4, $api['alerts']);
        // Same alerts, same order: the ids of the forms, each message after the previous one.
        preg_match_all('~name="alertId" value="(\d+)"~', $html, $found);
        $this->assertSame(array_column($api['alerts'], 'id'), array_map('intval', array_values(array_unique($found[1]))));
        $last = -1;
        foreach ($api['alerts'] as $alert) {
            $row = date('Y-m-d H:i', $alert['created_at']) . ' ' . AlertType::from($alert['type'])->label() . ' ' . $alert['message'];
            $position = strpos($text, $row);
            $this->assertNotFalse($position, $row);
            $this->assertGreaterThan($last, $position);
            $last = $position;
        }
        // The live list and the count are the same alerts.
        $this->assertSame(count($api['alerts']), $live['count']);
        preg_match_all('~name="alertId" value="(\d+)"~', $live['list'], $liveFound);
        $this->assertSame(array_column($api['alerts'], 'id'), array_map('intval', array_values(array_unique($liveFound[1]))));

        // The rules and the email note.
        $this->assertTrue($api['rules']['limit_reached']);
        $this->assertStringContainsString('name="limitReached" value="1" checked', $html);
        $this->assertStringContainsString('name="offlineMinutes" min="0" max="10080" value="' . $api['rules']['offline_minutes'] . '"', $html);
        $this->assertStringContainsString('name="unclassifiedMinutes" min="0" max="1440" value="' . $api['rules']['unclassified_minutes'] . '"', $html);
        $this->assertTrue($api['email_configured']);
        $this->assertStringContainsString('Alerts are also emailed', $text);
    }

    public function testReportPageAndApiAgreeOnThePeriodAndEveryChildsFigures(): void
    {
        $this->richConsole();

        $api = $this->get('/report');
        $text = self::text($this->page('/report'));

        $this->assertStringContainsString(
            date('Y-m-d H:i', $api['from']) . ' to ' . date('Y-m-d H:i', $api['to']) . ' (last 7 days)',
            $text
        );
        $this->assertSame(['ana', 'ben'], array_column($api['children'], 'id'));
        $last = -1;
        foreach ($api['children'] as $child) {
            $block = $child['id'] . ' — ' . self::hm($child['active_seconds']) . ' active';
            $position = strpos($text, $block);
            $this->assertNotFalse($position, $block);
            $this->assertGreaterThan($last, $position, 'same order of children');
            $last = $position;
        }
        // Per child: the groups and the sites, in the API's order, with the same time.
        $groups = [];
        $sites = [];
        foreach ($api['children'] as $child) {
            $groups[$child['id']] = array_map(static fn (array $row): string => $row['name'] . ' ' . self::hm($row['seconds']), $child['by_class']);
            $sites[$child['id']] = array_map(static fn (array $row): string => $row['site'] . ' ' . self::hm($row['seconds']), $child['top_sites']);
        }
        $this->assertSame(['Games 1 h 2 min', 'Default 18 min'], $groups['ana']);
        $this->assertSame(['minecraft.example 1 h 2 min', 'blockcraft.example 13 min', 'video.example 3 min'], $sites['ana']);
        $this->assertStringContainsString('App group Time ' . implode(' ', $groups['ana']) . ' Top sites Time ' . implode(' ', $sites['ana']), $text);
        $this->assertStringContainsString('App group Time ' . implode(' ', $groups['ben']), $text);
        $this->assertSame([], $sites['ben']);
    }

    public function testChartsPageAndApiShowTheSameRangeAndFigures(): void
    {
        $this->richConsole();

        $api = $this->get('/trends?days=7');
        $html = $this->page('/charts?days=7');
        $text = self::text($html);

        $this->assertSame(7, $api['days']);
        $this->assertStringContainsString('Daily time per child (last ' . $api['days'] . ' days)', $text);
        $dur = static fn (int $s): string => intdiv($s, 3600) . 'h ' . intdiv($s % 3600, 60) . 'm';
        $table = [];
        foreach ($api['children'] as $child) {
            $table[] = $child['id'] . ' ' . $dur($child['average_seconds']) . ' ' . $dur($child['last_7_seconds']) . ' ' . $dur($child['total_seconds']);
            $this->assertSame($child['total_seconds'], array_sum(array_column($child['per_day'], 'seconds')));
            $this->assertStringContainsString('<title>' . $child['id'] . '</title>', $html, 'a line for each child');
            $this->assertStringContainsString('user=' . $child['id'] . '">', $html, 'and an export for each');
        }
        $this->assertSame(['ana', 'ben'], array_column($api['children'], 'id'));
        $this->assertStringContainsString(implode(' ', $table), $text, 'the comparison rows, in the API\'s order');
        $this->assertSame(count($api['children']), substr_count($html, '<polyline'));
        $this->assertSame(count($api['children']), substr_count($html, 'class="compare-bar"'));
        // Every day of the range is a point of the line.
        $this->assertCount(7, $api['children'][0]['per_day']);
    }

    public function testSuggestionsPageAndApiOfferTheSameRulesInTheSameOrder(): void
    {
        $this->richConsole();

        $api = $this->get('/suggestions');
        $html = $this->page('/suggestions');
        $text = self::text($html);

        $this->assertSame(14, $api['window_days']);
        $this->assertStringContainsString('from the last ' . $api['window_days'] . ' days', $text);
        $this->assertNotSame([], $api['suggestions']);
        $this->assertSame(
            array_column($api['suggestions'], 'name'),
            $this->inputValues($html, 'className'),
            'the one-click forms, in order'
        );
        $this->assertSame(
            array_column($api['suggestions'], 'pattern'),
            $this->inputValues($html, 'pattern')
        );
        foreach ($api['suggestions'] as $suggestion) {
            $time = intdiv($suggestion['seconds'], 3600) . 'h ' . intdiv($suggestion['seconds'] % 3600, 60) . 'm';
            $count = $suggestion['title_count'] === 1 ? '1 title.' : $suggestion['title_count'] . ' titles.';
            $this->assertStringContainsString($suggestion['name'] . ' — ' . $time . ' across ' . $count . ' e.g. ' . implode(', ', $suggestion['examples']), $text);
        }
    }

    public function testThePatternPreviewPageShowsWhatTheApiCounts(): void
    {
        $this->richConsole();

        $api = $this->get('/patterns/preview?regex=' . rawurlencode('Level'));
        $text = self::text($this->page('/patterns/preview?regex=' . rawurlencode('Level')));

        $this->assertGreaterThan(0, $api['matched']);
        $this->assertStringContainsString('Matches ' . $api['matched'] . ' of ' . $api['total'] . ' window titles from the last ' . $api['days'] . ' days.', $text);
        foreach ($api['titles'] as $title) {
            $this->assertStringContainsString($title, $text);
        }
    }

    public function testThePatternCheckAgreesExceptThatThePageAnswersNothingForAnEmptyOne(): void
    {
        $this->freezeAtNoon();

        // Usable: the page answers 204, the API says usable.
        $this->assertSame(204, $this->request($this->app, 'GET', '/patterns/check?regex=steam')->getStatusCode());
        $this->assertSame(['usable' => true, 'reason' => null], $this->get('/patterns/check?regex=steam'));

        // Broken: the page's 400 body is the API's reason.
        $page = $this->request($this->app, 'GET', '/patterns/check?regex=%2Aalexia');
        $api = $this->get('/patterns/check?regex=%2Aalexia');
        $this->assertSame(400, $page->getStatusCode());
        $this->assertFalse($api['usable']);
        $this->assertSame($api['reason'], (string) $page->getBody());

        // Known difference, kept: an empty pattern is 204 on the page (nothing to complain about while typing)
        // and refused with a reason by the API (it is what saving does).
        foreach (['', '?regex=', '?regex=%20%20', '?regex[]=x'] as $query) {
            $this->assertSame(204, $this->request($this->app, 'GET', '/patterns/check' . $query)->getStatusCode(), $query);
            $this->assertSame(['usable' => false, 'reason' => 'Title pattern cannot be empty.'], $this->get('/patterns/check' . $query), $query);
        }
    }

    public function testTheCsvOfThePageAndOfTheApiIsTheSameFile(): void
    {
        $this->richConsole();

        foreach (['?days=7', '?days=7&user=ana', ''] as $query) {
            $page = $this->request($this->app, 'GET', '/export/activity.csv' . $query);
            $api = $this->apiGet($this->app, '/export/activity.csv' . $query, $this->secret);

            $this->assertSame(200, $page->getStatusCode(), $query);
            $this->assertSame(200, $api->getStatusCode(), $query);
            $csv = (string) $api->getBody(); // a stream of lines: read once
            $this->assertSame((string) $page->getBody(), $csv, $query);
            $this->assertStringContainsString('Level 1 - Blockcraft', $csv);
            foreach (['Content-Type', 'Content-Disposition', 'Cache-Control'] as $header) {
                $this->assertSame($page->getHeaderLine($header), $api->getHeaderLine($header), "$query $header");
            }
        }
    }

    /** @return list<string> the values of the text inputs of that name, in page order */
    private function inputValues(string $html, string $name): array
    {
        preg_match_all('~<input type="text" name="' . $name . '" value="([^"]*)"~', $html, $found);
        return array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5), $found[1]);
    }
}
