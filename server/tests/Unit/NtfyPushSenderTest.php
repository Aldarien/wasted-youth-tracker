<?php

namespace Zieren\WYT\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zieren\WYT\Domain\Notification\PushMessage;
use Zieren\WYT\Domain\Notification\PushSendException;
use Zieren\WYT\Infrastructure\Push\NtfyPushSender;
use Zieren\WYT\Infrastructure\Push\NtfySettings;

final class NtfyPushSenderTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function unreachable(): array
    {
        return [
            'nothing listening' => ['http://127.0.0.1:1/private-topic', 'refused'],
            'unknown name' => ['http://no-such-host.invalid/private-topic', 'getaddrinfo'],
        ];
    }

    #[DataProvider('unreachable')]
    public function testAFailedRequestSaysWhyWithoutTopicOrToken(string $url, string $reason): void
    {
        $sender = new NtfyPushSender(new NtfySettings($url, 'tk_secret', '', '', 2, 3));
        try {
            $sender->send(new PushMessage('Title', 'Body', 3, []));
            $this->fail('The request should not have succeeded.');
        } catch (PushSendException $error) {
            $this->assertStringContainsStringIgnoringCase($reason, $error->getMessage());
            $this->assertStringNotContainsString('private-topic', $error->getMessage());
            $this->assertStringNotContainsString('tk_secret', $error->getMessage());
        }
    }
}
