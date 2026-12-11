<?php

namespace Zieren\WYT\Application\Api;

use Zieren\WYT\Application\Api\Read\ActivitiesReader;
use Zieren\WYT\Application\Api\Read\ActivityReader;
use Zieren\WYT\Application\Api\Read\ChildReader;
use Zieren\WYT\Application\Api\Read\DevicesReader;
use Zieren\WYT\Application\Api\Read\OverviewReader;
use Zieren\WYT\Application\Api\Read\SettingsReader;

/** The parent API answered from this server's own data. */
final class LocalParentApi implements ParentApi
{
    public function __construct(
        private readonly OverviewReader $overview,
        private readonly ChildReader $children,
        private readonly ActivityReader $activity,
        private readonly ActivitiesReader $activities,
        private readonly SettingsReader $settings,
        private readonly DevicesReader $devices
    ) {
    }

    public function overview(): array
    {
        return $this->overview->read();
    }

    public function child(string $id, int $historyPage): ?array
    {
        return $this->children->read($id, $historyPage);
    }

    public function activity(): array
    {
        return $this->activity->read();
    }

    public function activities(): array
    {
        return $this->activities->read();
    }

    public function settings(): array
    {
        return $this->settings->read();
    }

    public function devices(): array
    {
        return $this->devices->read();
    }
}
