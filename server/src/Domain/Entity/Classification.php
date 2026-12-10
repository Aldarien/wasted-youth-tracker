<?php

namespace Zieren\WYT\Domain\Entity;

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
}
