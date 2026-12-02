<?php

namespace Zieren\WYT\Domain\Alert;

enum AlertType: string
{
    case LimitReached = 'limit_reached';
    case DeviceOffline = 'device_offline';
    case UnclassifiedSpike = 'unclassified_spike';
    case TimeRequest = 'time_request';

    public function label(): string
    {
        return match ($this) {
            self::LimitReached => 'Limit reached',
            self::DeviceOffline => 'Device offline',
            self::UnclassifiedSpike => 'Unclassified activity',
            self::TimeRequest => 'Time requested',
        };
    }
}
