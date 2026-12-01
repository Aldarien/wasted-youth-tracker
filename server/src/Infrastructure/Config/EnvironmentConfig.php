<?php

namespace Zieren\WYT\Infrastructure\Config;

use RuntimeException;

class EnvironmentConfig
{
    public function has(string $name): bool
    {
        return $this->raw($name . '_FILE') !== null || $this->raw($name) !== null;
    }

    /**
     * Returns the value of NAME, or the contents of the file named by NAME_FILE (Podman and
     * Kubernetes secrets can be mounted as files). Setting both is an error, so a stale
     * variable can never silently shadow a rotated secret.
     */
    public function getString(string $name, ?string $default = null): ?string
    {
        $file = $this->raw($name . '_FILE');
        if ($file !== null && $file !== '') {
            $direct = $this->raw($name);
            if ($direct !== null && $direct !== '') {
                throw new RuntimeException("Set only one of {$name} and {$name}_FILE, not both.");
            }
            return $this->readSecretFile($name . '_FILE', $file);
        }

        $value = $this->raw($name);
        if ($value === null) {
            return $default;
        }
        return $value === '' && $default !== null ? $default : $value;
    }

    private function raw(string $name): ?string
    {
        if (array_key_exists($name, $_ENV)) {
            return (string) $_ENV[$name];
        }
        $value = getenv($name);
        return $value === false ? null : $value;
    }

    private function readSecretFile(string $variable, string $path): string
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw new RuntimeException("{$variable} points to {$path}, which is not a readable file.");
        }
        // Secret files usually end with a newline that is not part of the value.
        return rtrim($contents, "\r\n");
    }

    public function getStringOrFail(string $name): string
    {
        $value = $this->getString($name);
        if ($value === null) {
            throw new RuntimeException("Missing required environment variable: {$name}");
        }
        return $value;
    }

    public function getInt(string $name, ?int $default = null): ?int
    {
        $value = $this->getString($name);
        if ($value === null) {
            return $default;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new RuntimeException("Environment variable {$name} must be an integer, got: {$value}");
        }
        return (int) $value;
    }

    public function getPositiveInt(string $name, ?int $default = null): int
    {
        $value = $this->getInt($name, $default);
        if ($value === null) {
            throw new RuntimeException("Missing required positive integer environment variable: {$name}");
        }
        if ($value <= 0) {
            throw new RuntimeException("Environment variable {$name} must be a positive integer, got: {$value}");
        }
        return $value;
    }

    public function getBool(string $name, bool $default = false): bool
    {
        $value = $this->getString($name);
        if ($value === null) {
            return $default;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new RuntimeException("Environment variable {$name} must be a boolean, got: {$value}");
        }
        return $parsed;
    }
}
