<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Action\V1\RxV1Request;
use Zieren\WYT\Domain\ValueObject\WindowSource;

final class RxV1RequestTest extends TestCase
{
    public function testParsesValidPayload(): void
    {
        $r = RxV1Request::parse(json_encode([
            'account' => ['sid' => 'S-1-5-21-1-2-3-1001', 'name' => 'kevin'],
            'last_error' => '',
            'windows' => [
                ['title' => 'YouTube', 'hostname' => 'www.youtube.com', 'process' => 'firefox.exe'],
                ['title' => 'Notepad', 'hostname' => null, 'process' => 'notepad.exe'],
            ],
        ]));

        $this->assertInstanceOf(RxV1Request::class, $r);
        $this->assertSame('kevin', $r->accountName);
        $this->assertSame(['YouTube', 'Notepad'], $r->titles);
        $this->assertSame(['www.youtube.com', null], $r->hostnames);
        $this->assertSame(['firefox.exe', 'notepad.exe'], array_map(static fn (WindowSource $s): ?string => $s->process, $r->sources));
    }

    public function testTheProgramPathAndPageAddressAreOptional(): void
    {
        $r = RxV1Request::parse(json_encode([
            'account' => ['sid' => 'S-1', 'name' => 'kevin'],
            'last_error' => '',
            'windows' => [
                ['title' => 'A', 'hostname' => 'a.com', 'process' => 'edge.exe', 'path' => 'C:\\Edge\\edge.exe', 'url' => 'a.com/x?q=1'],
                ['title' => 'B', 'hostname' => null, 'process' => 'b.exe', 'path' => '', 'url' => str_repeat('u', 3000)],
                ['title' => 'C', 'hostname' => null, 'process' => 'c.exe'],
            ],
        ]));

        $this->assertInstanceOf(RxV1Request::class, $r);
        $this->assertSame(['C:\\Edge\\edge.exe', null, null], array_map(static fn (WindowSource $s): ?string => $s->path, $r->sources));
        $this->assertSame('a.com/x?q=1', $r->sources[0]->url);
        $this->assertSame(2048, strlen((string) $r->sources[1]->url), 'cut to what is stored');
        $this->assertNull($r->sources[2]->url);
    }

    public function testParsesBatchPayload(): void
    {
        $r = RxV1Request::parse(json_encode([
            'account' => ['sid' => 'S-1', 'name' => 'kevin'],
            'last_error' => '',
            'idempotency_key' => 'abcdefghijklmnop',
            'samples' => [
                ['ts' => 100, 'windows' => [['title' => 'A', 'hostname' => null, 'process' => 'a.exe']]],
                ['ts' => 100, 'windows' => [['title' => 'B', 'hostname' => 'h', 'process' => 'b.exe']]],
            ],
        ]));

        $this->assertInstanceOf(RxV1Request::class, $r);
        $this->assertTrue($r->isBatch());
        $this->assertSame('abcdefghijklmnop', $r->idempotencyKey);
        $this->assertCount(2, $r->samples);
        $this->assertSame(100, $r->samples[1]->ts);
        // The response mirrors the last sample.
        $this->assertSame(['B'], $r->titles);
    }

    /**
     * @param array<string, mixed> $override
     * @param string[] $fields
     */
    #[DataProvider('invalidBatches')]
    public function testRejectsInvalidBatches(array $override, array $fields): void
    {
        $base = [
            'account' => ['sid' => 'S-1', 'name' => 'kevin'],
            'last_error' => '',
            'idempotency_key' => 'abcdefghijklmnop',
            'samples' => [['ts' => 100, 'windows' => []]],
        ];
        $this->assertSame($fields, RxV1Request::parse(json_encode($override + $base)));
    }

    /** @return array<string, array{array<string, mixed>, string[]}> */
    public static function invalidBatches(): array
    {
        return [
            'key too short' => [['idempotency_key' => 'short'], ['idempotency_key']],
            'key bad characters' => [['idempotency_key' => 'abcdefghijklmnop!'], ['idempotency_key']],
            'no samples' => [['samples' => []], ['samples']],
            'too many samples' => [['samples' => array_fill(0, 501, ['ts' => 1, 'windows' => []])], ['samples']],
            'windows beside samples' => [['windows' => []], ['windows']],
            'ts not an int' => [['samples' => [['ts' => '100', 'windows' => []]]], ['samples[0].ts']],
            'ts descending' => [['samples' => [['ts' => 5, 'windows' => []], ['ts' => 4, 'windows' => []]]], ['samples[1].ts']],
            'missing windows' => [['samples' => [['ts' => 5]]], ['samples[0].windows']],
        ];
    }

    public function testEmptyWindowsAreAllowed(): void
    {
        $r = RxV1Request::parse('{"account":{"sid":"S","name":"a"},"last_error":"x","windows":[]}');
        $this->assertInstanceOf(RxV1Request::class, $r);
        $this->assertSame([], $r->titles);
    }

    /**
     * @return array<string, array{string, string[]}>
     */
    public static function invalidBodies(): array
    {
        return [
            'empty' => ['', ['$']],
            'not json' => ['{nope', ['$']],
            'scalar' => ['5', ['$']],
            'list' => ['[1]', ['$']],
            'everything missing' => ['{}', ['account.sid', 'account.name', 'last_error', 'windows']],
            'bad window' => [
                '{"account":{"sid":"S","name":"a"},"last_error":"","windows":[{"title":"","hostname":1}]}',
                ['windows[0].title', 'windows[0].hostname', 'windows[0].process'],
            ],
            'hostname missing is invalid' => [
                '{"account":{"sid":"S","name":"a"},"last_error":"","windows":[{"title":"t","process":"p"}]}',
                ['windows[0].hostname'],
            ],
        ];
    }

    /**
     * @param string[] $fields
     */
    #[DataProvider('invalidBodies')]
    public function testRejectsInvalidBodies(string $body, array $fields): void
    {
        $this->assertSame($fields, RxV1Request::parse($body));
    }
}
