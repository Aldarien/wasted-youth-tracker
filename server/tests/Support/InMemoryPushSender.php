<?php

namespace Zieren\WYT\Tests\Support;

use Zieren\WYT\Domain\Notification\PushMessage;
use Zieren\WYT\Domain\Notification\PushSendException;
use Zieren\WYT\Domain\Notification\PushSender;

/** Records pushes; `failWith` makes every send throw. */
final class InMemoryPushSender implements PushSender
{
    /** @var list<PushMessage> */
    public array $sent = [];
    public ?string $failWith = null;

    public function send(PushMessage $message): void
    {
        if ($this->failWith !== null) {
            throw new PushSendException($this->failWith);
        }
        $this->sent[] = $message;
    }
}
