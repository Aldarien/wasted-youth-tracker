<?php

namespace Zieren\WYT\Application\ViewModel;

final class DashboardView
{
    /**
     * `programs` is keyed by the program's file name.
     *
     * @param array<int, array{user: string, from: int, to: int, time: string, duration: string, class: string, title: string, site: ?string, device: ?string, process: ?string, path: ?string, url: ?string}> $recentActivity
     * @param array<int, array{user: string, app: string, seconds: int, title: string, titles: list<string>, lastSeen: string, lastSeenAt: int, devices: list<string>, programs: array<array{process: string, path: ?string, url: ?string}>}> $unclassified
     * @param array<string, ChildStatusView> $children
     * @param array<int, array{user: string, site: string, seconds: int, lastSeen: int, devices: list<string>, programs: array<array{process: string, path: ?string, url: ?string}>}> $perSite
     */
    public function __construct(
        public readonly SetupProgressView $setup,
        public readonly int $userCount,
        public readonly int $classCount,
        public readonly int $totalLimitCount,
        public readonly array $recentActivity,
        public readonly array $unclassified,
        public readonly array $children,
        public readonly array $perSite = []
    ) {
    }

    /**
     * The same view with the status of each child taken from elsewhere (the parent API).
     *
     * @param array<string, ChildStatusView> $children
     */
    public function withChildren(array $children): self
    {
        return new self(
            $this->setup,
            $this->userCount,
            $this->classCount,
            $this->totalLimitCount,
            $this->recentActivity,
            $this->unclassified,
            $children,
            $this->perSite
        );
    }

    /**
     * The same view with the three lists of the activity feed taken from elsewhere (the parent API).
     *
     * @param array{recentActivity: array<int, array<string, mixed>>, unclassified: array<int, array<string, mixed>>, perSite: array<int, array<string, mixed>>} $feed
     */
    public function withFeed(array $feed): self
    {
        return new self(
            $this->setup,
            $this->userCount,
            $this->classCount,
            $this->totalLimitCount,
            $feed['recentActivity'],
            $feed['unclassified'],
            $this->children,
            $feed['perSite']
        );
    }
}
