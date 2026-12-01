<?php

namespace Zieren\WYT\Infrastructure\Health;

use RuntimeException;
use Zieren\WYT\Infrastructure\Config\EnvironmentConfig;
use Zieren\WYT\Infrastructure\Persistence\Connection;

class StartupHealthCheck
{
    /** @var string[] */
    private const REQUIRED_ENV_VARS = [
        'DB_NAME',
        'DB_USER',
        'DB_HOST',
    ];

    public function __construct(
        private readonly EnvironmentConfig $environmentConfig,
        private readonly Connection $connection,
        /** @var array<string, string> setting name => directory that must be writable */
        private readonly array $writableDirectories = []
    ) {
    }

    public function validate(): void
    {
        $unmet = [];
        foreach (self::REQUIRED_ENV_VARS as $name) {
            $value = $this->environmentConfig->getString($name);
            if ($value === null || $value === '') {
                $unmet[] = "The environment variable {$name} is missing or empty.";
            }
        }

        foreach ($this->writableDirectories as $setting => $directory) {
            $problem = self::directoryProblem($directory);
            if ($problem !== null) {
                $unmet[] = "{$setting} ({$directory}) {$problem} "
                    . 'Mount a writable volume or tmpfs there, or point the setting at a writable path.';
            }
        }

        if ($unmet) {
            throw new RuntimeException($this->format($unmet));
        }

        try {
            $this->connection->query('SELECT 1');
        } catch (\Throwable $exception) {
            throw new RuntimeException(
                'Unable to connect to the database: ' . $exception->getMessage(),
                0,
                $exception
            );
        }
    }

    /** Null when the directory exists (or can be created) and is writable. */
    public static function directoryProblem(string $directory): ?string
    {
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            $user = function_exists('posix_geteuid') ? ' as uid ' . posix_geteuid() : '';
            return "does not exist and cannot be created{$user}.";
        }
        if (!is_writable($directory)) {
            $user = function_exists('posix_geteuid') ? ' by uid ' . posix_geteuid() : '';
            return "is not writable{$user}.";
        }
        return null;
    }

    /**
     * @param string[] $messages
     */
    private function format(array $messages): string
    {
        return '<p><b>The following requirements are not met:</b></p>'
            . '<ul><li>' . implode('</li><li>', $messages) . '</li></ul><hr />';
    }
}
