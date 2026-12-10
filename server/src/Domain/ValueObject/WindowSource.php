<?php

namespace Zieren\WYT\Domain\ValueObject;

/**
 * Where a window came from: the program's file name, its full path and, for a browser, the page
 * address. Each is null when the PC did not report it.
 */
final class WindowSource
{
    private function __construct(
        public readonly ?string $process,
        public readonly ?string $path,
        public readonly ?string $url
    ) {
    }

    /** Empty text counts as not reported; longer text is cut to the size of its column. */
    public static function of(?string $process, ?string $path = null, ?string $url = null): self
    {
        $cut = static fn (?string $s, int $max): ?string => $s === null || $s === '' ? null : mb_strcut($s, 0, $max, 'UTF-8');
        return new self($cut($process, 128), $cut($path, 512), $cut($url, 2048));
    }
}
