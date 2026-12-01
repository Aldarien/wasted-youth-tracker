<?php

namespace Zieren\WYT\Infrastructure\Http;

use Generator;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Read-only PSR-7 body that pulls chunks from a generator on demand, so a large export is
 * written to the client as it is produced instead of being built in memory first.
 */
final class GeneratorStream implements StreamInterface
{
    private string $buffer = '';
    private int $position = 0;

    /** @param Generator<int, string> $chunks */
    public function __construct(private readonly Generator $chunks)
    {
    }

    public function read(int $length): string
    {
        while (strlen($this->buffer) < $length && $this->chunks->valid()) {
            $this->buffer .= $this->chunks->current();
            $this->chunks->next();
        }
        $out = substr($this->buffer, 0, $length);
        $this->buffer = (string) substr($this->buffer, strlen($out));
        $this->position += strlen($out);
        return $out;
    }

    public function eof(): bool
    {
        return $this->buffer === '' && !$this->chunks->valid();
    }

    public function getContents(): string
    {
        $all = '';
        while (!$this->eof()) {
            $all .= $this->read(8192);
        }
        return $all;
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Stream is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Stream is not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
