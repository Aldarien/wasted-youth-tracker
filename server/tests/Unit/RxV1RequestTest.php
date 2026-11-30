<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Action\V1\RxV1Request;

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
        $this->assertSame(['firefox.exe', 'notepad.exe'], $r->processes);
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
