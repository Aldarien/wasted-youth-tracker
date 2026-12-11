<?php

namespace Zieren\WYT\Application\Api\Read;

/** One Windows account of a device. */
final class AccountData
{
    /**
     * @param array<string, mixed> $accountView one DeviceAccountView::toArray(), optionally with `deviceName`
     * @return array<string, mixed> `device` is null when the input names no device
     */
    public static function from(array $accountView): array
    {
        return [
            'account_id' => $accountView['id'],
            'device_id' => $accountView['deviceId'],
            'sid' => $accountView['sid'],
            'name' => $accountView['name'],
            'mode' => $accountView['mode'],
            'child' => $accountView['childId'],
            'first_seen_at' => $accountView['firstSeenAt'],
            'last_seen_at' => $accountView['lastSeenAt'],
            'device' => $accountView['deviceName'] ?? null,
        ];
    }
}
