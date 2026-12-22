<?php

namespace Zieren\WYT\Domain\Event;

final class ClassRenamed implements Event
{
    public function __construct(
        public readonly int $classId,
        public readonly string $oldName,
        public readonly string $newName
    ) {
    }
}
