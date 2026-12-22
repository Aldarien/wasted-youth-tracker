<?php

namespace Zieren\WYT\Application\Api\Read;

/** Stored settings as a list: data keyed by a variable name is never a JSON object. */
final class SettingsData
{
    /**
     * @param array<array-key, mixed> $config key => value
     * @return list<array{key: string, value: string}> in the order of the input
     */
    public static function from(array $config): array
    {
        $settings = [];
        foreach ($config as $key => $value) {
            $settings[] = ['key' => (string) $key, 'value' => (string) $value];
        }
        return $settings;
    }
}
