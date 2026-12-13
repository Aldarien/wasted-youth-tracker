<?php

namespace Zieren\WYT\Application\ViewModel;

use Zieren\WYT\Domain\Entity\ActivityClass;
use Zieren\WYT\Domain\Entity\Classification;
use Zieren\WYT\Domain\Entity\User;

/** What the forms of the console are built from: the children, the activities with their patterns and each child's limits. */
final class AdminPageView
{
    /**
     * @param User[] $users
     * @param ActivityClass[] $classes
     * @param array<int, list<Classification>> $classifications
     * @param array<string, array<int, array<string, mixed>>> $limits
     */
    public function __construct(
        public readonly array $users,
        public readonly array $classes,
        public readonly array $classifications,
        public readonly array $limits
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'users' => $this->users,
            'classes' => $this->classes,
            'classifications' => $this->classifications,
            'limits' => $this->limits,
        ];
    }
}
