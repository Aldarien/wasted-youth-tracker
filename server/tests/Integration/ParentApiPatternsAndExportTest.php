<?php

namespace Zieren\WYT\Tests\Integration;

use Psr\Http\Message\ResponseInterface;
use Zieren\WYT\Application\Service\RecordActivityService;
use Zieren\WYT\Domain\Audit\AuditLogQuery;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

final class ParentApiPatternsAndExportTest extends ParentApiTestCase
{
    private const CSV_HEADER = "child,start,end,seconds,app_group,title,site\r\n";

    private function answer(string $path): ResponseInterface
    {
        return $this->apiGet($this->app, $path, $this->secret);
    }

    /** @param list<string> $titles */
    private function record(string $child, array $titles): void
    {
        $this->addChild($child);
        $this->service(RecordActivityService::class)
            ->execute($child, '', $titles, array_fill(0, count($titles), null));
    }

    private function assertError(int $status, string $code, ResponseInterface $response): string
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $error = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['error'];
        $this->assertSame($code, $error['code']);
        return $error['message'];
    }

    public function testPreviewCountsMatchingTitles(): void
    {
        $this->record('ana', ['Steam', 'Steam (beta)', 'Steamroller', 'Notes']);

        $built = $this->get('/patterns/preview?mode=contains&words=steam&whole=1');
        $typed = $this->get('/patterns/preview?regex=%5Enotes%24');

        sort($built['titles']);
        $this->assertSame(
            [
                'pattern' => '(?<!\w)steam(?!\w)',
                'days' => 30,
                'total' => 4,
                'matched' => 2,
                'titles' => ['Steam', 'Steam (beta)'],
            ],
            $built
        );
        $this->assertSame(
            ['pattern' => '^notes$', 'days' => 30, 'total' => 4, 'matched' => 1, 'titles' => ['Notes']],
            $typed
        );
    }

    public function testPreviewOfAFreshInstallListsNothing(): void
    {
        $this->assertSame(
            ['pattern' => 'steam', 'days' => 30, 'total' => 0, 'matched' => 0, 'titles' => []],
            $this->get('/patterns/preview?regex=steam')
        );
    }

    public function testPreviewTreatsArrayParametersAsAbsent(): void
    {
        $this->assertSame('steam', $this->get('/patterns/preview?mode[]=contains&regex=steam')['pattern']);
        $this->assertSame('steam', $this->get('/patterns/preview?mode=contains&words=steam&whole[]=1')['pattern']);
    }

    public function testPreviewReplacesInvalidUtf8InTitles(): void
    {
        $this->addChild('ana');
        $now = time();
        (new PdoActivityRepository($this->connection))
            ->save(new ActivityRecord('ana', $now - 60, $now - 60, $now - 5, 1, "caf\xC3"));

        $this->assertSame(["caf\u{FFFD}"], $this->get('/patterns/preview?regex=caf')['titles']);
    }

    public function testBadPatternIsAnInvalidRequest(): void
    {
        $broken = $this->answer('/patterns/preview?regex=*alexia');
        $missing = $this->answer('/patterns/preview');
        $halfALetter = $this->answer('/patterns/preview?regex=%C3');

        $this->assertStringContainsString(
            'That pattern is not valid',
            $this->assertError(400, 'invalid_request', $broken)
        );
        $this->assertSame('Title pattern cannot be empty.', $this->assertError(400, 'invalid_request', $missing));
        $this->assertError(400, 'invalid_request', $halfALetter);
    }

    public function testCheckReportsUsability(): void
    {
        $this->assertSame(['usable' => true, 'reason' => null], $this->get('/patterns/check?regex=steam'));

        // "a\ " is a pattern as typed, but not once trimmed, which is how it would be saved.
        $unusable = $this->get('/patterns/check?regex=a%5C%20');

        $this->assertSame(['usable', 'reason'], array_keys($unusable));
        $this->assertFalse($unusable['usable']);
        $this->assertNotSame('', (string) $unusable['reason']);
    }

    public function testCheckRefusesAnEmptyPatternAsSavingDoes(): void
    {
        $refused = ['usable' => false, 'reason' => 'Title pattern cannot be empty.'];

        foreach (['', '?regex=', '?regex=%20%20'] as $query) {
            $this->assertSame($refused, $this->get("/patterns/check$query"), $query);
        }
    }

    public function testArrayRegexIsTreatedAsEmpty(): void
    {
        $this->assertSame($this->get('/patterns/check'), $this->get('/patterns/check?regex[]=x'));
    }

    public function testExportStreamsCsvAndAuditsTheToken(): void
    {
        $noon = $this->freezeAtNoon();
        $now = $noon->getTimestamp();
        $this->addChild('ana');
        $this->addChild('ben');
        $activity = new PdoActivityRepository($this->connection);
        $activity->save(new ActivityRecord('ana', $now - 100, $now - 100, $now - 40, 1, 'Mine'));
        $activity->save(new ActivityRecord('ben', $now - 100, $now - 100, $now - 40, 1, 'Not mine'));

        $response = $this->answer('/export/activity.csv?user=ana&days=100000');
        $csv = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $csv);
        $this->assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            'attachment; filename="activity-' . $noon->format('Y-m-d') . '.csv"',
            $response->getHeaderLine('Content-Disposition')
        );
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertStringStartsWith(self::CSV_HEADER . 'ana,', $csv);
        $this->assertStringContainsString(',60,Default,Mine,', $csv);
        $this->assertStringNotContainsString('Not mine', $csv);

        $entry = $this->service(AuditLogQuery::class)->latest(1)[0];
        $this->assertSame('ExportActivityCsv', $entry->action);
        $this->assertSame('Phone', $entry->tokenName);
        $this->assertStringStartsWith('api-', (string) $entry->parentName);
        $this->assertSame('ana', $entry->subject);
        $this->assertSame('{"days":90,"children":["ana"]}', $entry->detail);
    }

    public function testExportTreatsArrayParametersAsAbsent(): void
    {
        $this->addChild('ana');
        $this->addChild('ben');

        $response = $this->answer('/export/activity.csv?user[]=ana&days[]=3');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            '{"days":30,"children":["ana","ben"]}',
            $this->service(AuditLogQuery::class)->latest(1)[0]->detail
        );
    }

    public function testExportOfAFreshInstallIsOnlyTheHeader(): void
    {
        $response = $this->answer('/export/activity.csv');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::CSV_HEADER, (string) $response->getBody());
    }

    public function testExportOfUnknownChildIsNotFound(): void
    {
        $this->addChild('ana');

        $response = $this->answer('/export/activity.csv?user=nobody');

        $this->assertSame('No such child.', $this->assertError(404, 'not_found', $response));
        $this->assertSame([], $this->service(AuditLogQuery::class)->latest(1));
    }
}
