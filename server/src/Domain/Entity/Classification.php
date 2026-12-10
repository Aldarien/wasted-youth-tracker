<?php

namespace Zieren\WYT\Domain\Entity;

use Zieren\WYT\Domain\Service\TitleMatcher;

/**
 * One rule of an activity: a window-title pattern (a regular expression), or a site (a host name,
 * which also stands for its subdomains) in `$regex`.
 */
final class Classification
{
    public const KIND_TITLE = 'title';
    public const KIND_SITE = 'site';

    public function __construct(
        public readonly int $id,
        public readonly int $classId,
        public readonly int $priority,
        public readonly string $regex,
        public readonly string $kind = self::KIND_TITLE
    ) {
    }

    /** False for a title pattern saved earlier that the app cannot run. */
    public function isUsable(): bool
    {
        return $this->kind === self::KIND_SITE || TitleMatcher::error($this->regex) === null;
    }
}
