<?php

namespace Zieren\WYT\Domain\Notification;

/** Port for push notifications (ntfy); the implementation lives in Infrastructure. */
interface PushSender
{
    /** @throws PushSendException when the server could not be reached or refused the message */
    public function send(PushMessage $message): void;
}
