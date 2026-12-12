<?php

namespace Zieren\WYT\Tests\Integration;

use Zieren\WYT\Domain\Audit\AuditLogQuery;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/**
 * /report, /charts, /suggestions, /export/activity.csv and /patterns/check as they are today, pinned before
 * the pages move onto the parent API. Facts under a frozen clock; the figures follow from PageTestCase::richConsole().
 */
final class ReportingPagesCharacterizationTest extends PageTestCase
{
    public function testTheReportShowsTheWeekPerChildWithGroupsAndSites(): void
    {
        $fixture = $this->richConsole();
        $noon = $fixture['noon'];

        $html = $this->page('/report');
        $text = self::text($html);

        $this->assertStringContainsString('<title>Wasted Youth Tracker - Weekly report</title>', $html);
        $this->assertStringContainsString('id="alerts-live"', $html, 'the banner box is on the page');
        $this->assertStringContainsString(
            $noon->modify('-7 days')->format('Y-m-d H:i') . ' to ' . $noon->format('Y-m-d H:i') . ' (last 7 days)',
            $text
        );
        // ana: 3720 + 100 + 200 + 775 s in all; Games 3720 s, the rest 1075 s; three sites. Biggest first.
        $this->assertStringContainsString(
            'ana — 1 h 20 min active App group Time Games 1 h 2 min Default 18 min '
            . 'Top sites Time minecraft.example 1 h 2 min blockcraft.example 13 min video.example 3 min',
            $text
        );
        // ben: 110 + 120 + 160 s in one group, no site.
        $this->assertStringContainsString('ben — 7 min active App group Time Default 7 min', $text);
        $this->assertSame(1, substr_count($text, 'ben — '));
        $this->assertSame(1, substr_count($text, 'Top sites'), 'ben has no sites, so no table');
        $this->assertStringNotContainsString('No activity recorded.', $text);
    }

    public function testAChildWithoutActivityAndAFreshInstallHaveTheirOwnWords(): void
    {
        $this->freezeAtNoon();
        $fresh = self::text($this->page('/report'));
        $this->addChild('cat');

        $withChild = self::text($this->page('/report'));

        $this->assertStringContainsString('No children are set up yet.', $fresh);
        $this->assertStringContainsString('cat — 0 min active No activity recorded.', $withChild);
        $this->assertStringNotContainsString('No children are set up yet.', $withChild);
    }

    public function testTheChartsPageDrawsOneLinePerChildAndComparesThem(): void
    {
        $noon = $this->richConsole()['noon'];

        $html = $this->page('/charts?days=7');
        $text = self::text($html);

        $this->assertStringContainsString('<svg class="trend-chart" viewBox="0 0 720 280"', $html);
        $this->assertStringContainsString('Line chart of daily screen time per child over the last 7 days', $html);
        $this->assertSame(2, substr_count($html, '<polyline'));
        $this->assertStringContainsString('stroke="#0072B2" stroke-width="2.5"', $html);
        $this->assertStringContainsString('<title>ana</title>', $html);
        $this->assertStringContainsString('<title>ben</title>', $html);
        // The busiest day is 4795 s, so the axis climbs to 2h; a tick every second day, and the last.
        foreach (['0h', '1h', '2h'] as $label) {
            $this->assertStringContainsString('text-anchor="end">' . $label . '</text>', $html);
        }
        foreach ([6, 4, 2, 0] as $ago) {
            $this->assertStringContainsString('text-anchor="middle">' . $noon->modify("-$ago days")->format('m-d') . '</text>', $html);
        }
        $this->assertStringContainsString('Daily time per child (last 7 days)', $text);
        $this->assertStringContainsString('Children side by side', $text);
        $this->assertStringContainsString('Child Average per day Last 7 days Total (7 days) ana 0h 11m 1h 19m 1h 19m ben 0h 0m 0h 6m 0h 6m', $text);
        $this->assertSame(2, substr_count($html, 'class="compare-bar"'));
        $this->assertStringContainsString('<strong>ana</strong>', $html);

        foreach ([14, 30, 90] as $days) {
            $this->assertStringContainsString('<a href="/charts?days=' . $days . '">' . $days . ' days</a>', $html);
        }
        $this->assertStringContainsString('<a href="/charts?days=7" aria-current="true">7 days</a>', $html);
        $this->assertStringContainsString('<a href="/export/activity.csv?days=7">All children, last 7 days</a>', $html);
        $this->assertStringContainsString('<a href="/export/activity.csv?days=7&amp;user=ana">ana, last 7 days</a>', $html);
        $this->assertStringContainsString('<a href="/export/activity.csv?days=7&amp;user=ben">ben, last 7 days</a>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString(' style=', $html);
    }

    public function testTheChartsPageClampsTheRangeAndReadsGarbageAsOneDay(): void
    {
        $this->richConsole();

        $default = self::text($this->page('/charts'));
        $tooMany = self::text($this->page('/charts?days=9999'));
        $word = self::text($this->page('/charts?days=abc'));
        $zero = self::text($this->page('/charts?days=0'));

        $this->assertStringContainsString('Daily time per child (last 30 days)', $default);
        $this->assertStringContainsString('Daily time per child (last 90 days)', $tooMany);
        // The page casts to int before it clamps: text becomes 0 and then 1 (the API reads it as absent: 30).
        $this->assertStringContainsString('Daily time per child (last 1 days)', $word);
        $this->assertStringContainsString('Daily time per child (last 1 days)', $zero);
    }

    public function testAFreshInstallHasNoChartsAndNothingToSuggest(): void
    {
        $this->freezeAtNoon();

        $charts = $this->page('/charts');
        $suggestions = self::text($this->page('/suggestions'));

        $this->assertStringContainsString('No children yet. <a href="/">Add one</a> to see charts.', $charts);
        $this->assertStringNotContainsString('<polyline', $charts);
        $this->assertStringContainsString('<a href="/export/activity.csv?days=30">All children, last 30 days</a>', $charts);
        $this->assertStringContainsString('Nothing to suggest right now: no unclassified activity in the last 14 days.', $suggestions);
    }

    public function testTheExportReadsDaysAsThePageCastsThem(): void
    {
        $fixture = $this->richConsole();
        $old = $fixture['now'] - 3 * 86400;
        (new PdoActivityRepository($this->connection))
            ->save(new ActivityRecord('ana', 1, $old - 100, $old - 40, 1, 'Old window'));
        $audit = $this->service(AuditLogQuery::class);
        $export = function (string $query) use ($audit): array {
            $response = $this->request($this->app, 'GET', '/export/activity.csv' . $query);
            $this->assertSame(200, $response->getStatusCode(), $query);
            $entry = $audit->latest(1)[0];
            $this->assertSame('ExportActivityCsv', $entry->action);
            return [(string) $response->getBody(), $entry->detail, $entry->subject];
        };

        [$csv, $detail, $subject] = $export('');
        $this->assertStringContainsString("child,start,end,seconds,app_group,title,site\r\n", $csv);
        $this->assertStringContainsString('Old window', $csv);
        $this->assertSame('{"days":30,"children":["ana","ben"]}', $detail);
        $this->assertSame('all children', $subject);

        $cases = [
            '?days=100000' => [90, true],
            '?days=7' => [7, true],
            '?days=2' => [2, false],
            '?days=abc' => [1, false],
            '?days=' => [1, false],
            '?days=0' => [1, false],
            '?days=-5' => [1, false],
            '?days[]=3' => [1, false],
        ];
        foreach ($cases as $query => [$days, $hasOld]) {
            [$csv, $detail] = $export($query);
            $this->assertSame('{"days":' . $days . ',"children":["ana","ben"]}', $detail, $query);
            $this->assertSame($hasOld, str_contains($csv, 'Old window'), $query);
        }

        [, $detail, $subject] = $export('?user=ana&days=7');
        $this->assertSame('{"days":7,"children":["ana"]}', $detail);
        $this->assertSame('ana', $subject);
        [, , $subject] = $export('?user[]=ana');
        $this->assertSame('all children', $subject, 'a user that is not text counts as absent');
        $this->assertSame(404, $this->request($this->app, 'GET', '/export/activity.csv?user=ANA')->getStatusCode(), 'ids are compared as they are');
    }

    public function testTheExportNamesTheSessionParentInTheAudit(): void
    {
        $this->richConsole();

        $this->request($this->app, 'GET', '/export/activity.csv?days=7');

        $rows = $this->connection->query("SELECT parent_id, token_id FROM audit_log WHERE action = 'ExportActivityCsv'");
        $this->assertCount(1, $rows);
        $this->assertSame($this->parentId, (int) $rows[0]['parent_id']);
        $this->assertNull($rows[0]['token_id']);
    }

    public function testTheSuggestionsPageOffersTheUnsortedAppsInOneClickForms(): void
    {
        $this->richConsole();

        $html = $this->page('/suggestions');
        $text = self::text($html);

        $this->assertStringContainsString('from the last 14 days that no app group covers yet', $text);
        // Blockcraft: 775 s (0h 12m) in one title; the biggest first.
        $this->assertStringContainsString('Blockcraft — 0h 12m across 1 title. e.g. Level 1 - Blockcraft', $text);
        $this->assertStringContainsString('<input type="text" name="className" value="Blockcraft"', $html);
        $this->assertStringContainsString('<input type="text" name="pattern" value=".*Blockcraft.*"', $html);
        $this->assertStringContainsString('<input type="hidden" name="priority" value="10">', $html);
        $this->assertStringContainsString('<input type="submit" name="addRuleFromSuggestion" value="Create rule">', $html);
        $this->assertStringContainsString('<form method="post" action="/"', $html);
        $this->assertStringContainsString('name="_csrf"', $html);
        $this->assertLessThan(strpos($html, 'value="Browser"'), strpos($html, 'value="Blockcraft"'), 'biggest first');
        $this->assertStringNotContainsString('Minecraft', $html, 'a sorted activity is not suggested');
    }

    public function testTheChecksOfAPatternAnswerNothingForAnEmptyOne(): void
    {
        $this->freezeAtNoon();

        foreach (['/patterns/check', '/patterns/check?regex=', '/patterns/check?regex=%20%20', '/patterns/check?regex[]=x', '/patterns/check?regex=steam'] as $path) {
            $response = $this->request($this->app, 'GET', $path);
            $this->assertSame(204, $response->getStatusCode(), $path);
            $this->assertSame('', (string) $response->getBody(), $path);
        }
        $broken = $this->request($this->app, 'GET', '/patterns/check?regex=%2Aalexia');
        $this->assertSame(400, $broken->getStatusCode());
        $this->assertSame('text/plain; charset=utf-8', $broken->getHeaderLine('Content-Type'));
        $this->assertNotSame('', (string) $broken->getBody());
    }
}
