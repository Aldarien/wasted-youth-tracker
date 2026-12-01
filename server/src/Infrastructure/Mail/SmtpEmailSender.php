<?php

namespace Zieren\WYT\Infrastructure\Mail;

use Zieren\WYT\Domain\Notification\EmailMessage;
use Zieren\WYT\Domain\Notification\EmailSendException;
use Zieren\WYT\Domain\Notification\EmailSender;

/**
 * Minimal SMTP client (RFC 5321): implicit TLS or STARTTLS, AUTH PLAIN, one multipart
 * (text + HTML) message per connection. Certificates are verified for encrypted connections.
 */
final class SmtpEmailSender implements EmailSender
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(private readonly MailSettings $settings)
    {
    }

    public function send(EmailMessage $message): void
    {
        try {
            $this->connect();
            $this->conversation($message);
        } catch (EmailSendException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new EmailSendException('SMTP error: ' . $e->getMessage(), 0, $e);
        } finally {
            $this->close();
        }
    }

    private function connect(): void
    {
        $s = $this->settings;
        $scheme = $s->encryption === MailSettings::ENCRYPTION_TLS ? 'tls' : 'tcp';
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $s->host]]);
        $socket = @stream_socket_client(
            "{$scheme}://{$s->host}:{$s->port}",
            $errno,
            $error,
            $s->timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new EmailSendException("Cannot connect to {$s->host}:{$s->port}: {$error} ({$errno})");
        }
        stream_set_timeout($socket, $s->timeoutSeconds);
        $this->socket = $socket;
        $this->expect([220]);
    }

    private function conversation(EmailMessage $message): void
    {
        $s = $this->settings;
        $hello = gethostname() ?: 'localhost';
        $this->command('EHLO ' . $hello, [250]);
        if ($s->encryption === MailSettings::ENCRYPTION_STARTTLS) {
            $this->command('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($this->socket(), true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new EmailSendException('STARTTLS handshake failed.');
            }
            $this->command('EHLO ' . $hello, [250]);
        }
        if ($s->username !== '') {
            $this->command('AUTH PLAIN ' . base64_encode("\0{$s->username}\0{$s->password}"), [235]);
        }
        $this->command('MAIL FROM:<' . $s->from . '>', [250]);
        foreach ($message->to as $recipient) {
            $this->command('RCPT TO:<' . $recipient . '>', [250, 251]);
        }
        $this->command('DATA', [354]);
        $this->write(self::dotStuff($this->render($message)) . "\r\n.");
        $this->expect([250]);
        $this->command('QUIT', [221]);
    }

    public function render(EmailMessage $message): string
    {
        $boundary = 'wyt-' . bin2hex(random_bytes(12));
        $headers = [
            'From: ' . $this->settings->from,
            'To: ' . implode(', ', $message->to),
            'Subject: =?UTF-8?B?' . base64_encode(self::singleLine($message->subject)) . '?=',
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@wyt>',
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        ];
        $part = static fn (string $type, string $body): string => "--{$boundary}\r\n"
            . "Content-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body), 76, "\r\n");
        return implode("\r\n", $headers) . "\r\n\r\n"
            . $part('text/plain', $message->textBody)
            . $part('text/html', $message->htmlBody)
            . "--{$boundary}--";
    }

    /** Lines starting with a dot are doubled so they cannot end the DATA section. */
    public static function dotStuff(string $data): string
    {
        return (string) preg_replace('/^\./m', '..', $data);
    }

    private static function singleLine(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }

    /** @param list<int> $codes */
    private function command(string $line, array $codes): void
    {
        $this->write($line);
        $this->expect($codes);
    }

    private function write(string $data): void
    {
        $payload = $data . "\r\n";
        if (@fwrite($this->socket(), $payload) !== strlen($payload)) {
            throw new EmailSendException('Connection lost while sending.');
        }
    }

    /** @param list<int> $codes */
    private function expect(array $codes): void
    {
        do {
            $line = fgets($this->socket(), 1024);
            if ($line === false) {
                throw new EmailSendException('Connection lost or timed out waiting for the server.');
            }
            $more = strlen($line) > 3 && $line[3] === '-';
        } while ($more);
        $code = (int) substr($line, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new EmailSendException('Unexpected SMTP reply: ' . trim($line));
        }
    }

    /** @return resource */
    private function socket()
    {
        if ($this->socket === null) {
            throw new EmailSendException('Not connected.');
        }
        return $this->socket;
    }

    private function close(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }
}
