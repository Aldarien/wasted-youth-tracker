<?php

namespace Zieren\WYT\Application\Api\Read;

/** The block and allow lists of one scope (a child, or everyone) and what happens when time is up. */
final class AccessScopeData
{
    /**
     * @param array<string, mixed> $scope ClientConfigService::accessScope(), which has all six lists
     * @return array<string, mixed>
     */
    public static function from(array $scope): array
    {
        return [
            'lists' => $scope['lists'],
            'only_allowed_sites' => $scope['only_allowed_sites'],
            'only_allowed_apps' => $scope['only_allowed_apps'],
            'time_up' => $scope['time_up'],
            'on_return' => $scope['on_return'],
        ];
    }
}
