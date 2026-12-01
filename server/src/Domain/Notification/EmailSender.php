<?php

namespace Zieren\WYT\Domain\Notification;

/** Port for outgoing email; the SMTP implementation lives in Infrastructure. */
interface EmailSender
{
    /** @throws EmailSendException when the message could not be handed to the mail server */
    public function send(EmailMessage $message): void;
}
