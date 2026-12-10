<?php

namespace Zieren\WYT\Application\Action\V1;

use Zieren\WYT\Domain\ValueObject\WindowSource;

/**
 * Validated body of POST /v1/rx (docs/api/v1.md section 4.3).
 *
 * Two shapes: a single sample (`windows`, taken now) or an offline batch (`idempotency_key` plus
 * `samples`, each with its own client timestamp). In a batch, `titles`, `hostnames` and `sources`
 * are those of the last sample, which is the one the response `windows` mirror.
 */
final class RxV1Request
{
    public const MAX_BODY_BYTES = 262144;
    /** Width of device_accounts.windows_sid. */
    public const MAX_SID_BYTES = 184;
    public const MAX_SAMPLES = 500;
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{16,64}$/';

    /**
     * @param string[] $titles
     * @param (string|null)[] $hostnames
     * @param list<WindowSource> $sources
     * @param RxSample[] $samples
     */
    private function __construct(
        public readonly string $sid,
        public readonly string $accountName,
        public readonly string $lastError,
        public readonly array $titles,
        public readonly array $hostnames,
        public readonly array $sources,
        public readonly ?string $idempotencyKey = null,
        public readonly array $samples = []
    ) {
    }

    public function isBatch(): bool
    {
        return $this->idempotencyKey !== null;
    }

    /**
     * @return self|string[] the request, or the JSON paths of every invalid field
     */
    public static function parse(string $body): self|array
    {
        if (trim($body) === '') {
            return ['$'];
        }
        $data = json_decode($body, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            return ['$'];
        }

        $errors = [];
        $account = $data['account'] ?? null;
        $sid = is_array($account) ? ($account['sid'] ?? null) : null;
        $name = is_array($account) ? ($account['name'] ?? null) : null;
        if (!is_string($sid) || $sid === '' || strlen($sid) > self::MAX_SID_BYTES) {
            $errors[] = 'account.sid';
        }
        if (!is_string($name) || trim($name) === '') {
            $errors[] = 'account.name';
        }

        $lastError = $data['last_error'] ?? null;
        if (!is_string($lastError)) {
            $errors[] = 'last_error';
        }

        $isBatch = array_key_exists('samples', $data) || array_key_exists('idempotency_key', $data);
        $key = null;
        $samples = [];
        $titles = [];
        $hostnames = [];
        $sources = [];

        if ($isBatch) {
            $key = $data['idempotency_key'] ?? null;
            if (!is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
                $errors[] = 'idempotency_key';
            }
            if (array_key_exists('windows', $data)) {
                $errors[] = 'windows';
            }
            $rawSamples = $data['samples'] ?? null;
            if (!is_array($rawSamples) || !array_is_list($rawSamples) || $rawSamples === []
                || count($rawSamples) > self::MAX_SAMPLES) {
                $errors[] = 'samples';
            } else {
                $previous = null;
                foreach ($rawSamples as $i => $raw) {
                    $ts = is_array($raw) ? ($raw['ts'] ?? null) : null;
                    if (!is_int($ts) || $ts <= 0 || ($previous !== null && $ts < $previous)) {
                        $errors[] = "samples[$i].ts";
                    } else {
                        $previous = $ts;
                    }
                    $parsed = self::parseWindows(is_array($raw) ? ($raw['windows'] ?? null) : null, "samples[$i].windows", $errors);
                    $samples[] = new RxSample(is_int($ts) ? $ts : 0, $parsed[0], $parsed[1], $parsed[2]);
                }
                $last = $samples[count($samples) - 1];
                [$titles, $hostnames, $sources] = [$last->titles, $last->hostnames, $last->sources];
            }
        } else {
            [$titles, $hostnames, $sources] = self::parseWindows($data['windows'] ?? null, 'windows', $errors);
        }

        if ($errors) {
            return $errors;
        }
        return new self(
            (string) $sid,
            mb_substr(trim((string) $name), 0, 256),
            (string) $lastError,
            $titles,
            $hostnames,
            $sources,
            is_string($key) ? $key : null,
            $samples
        );
    }

    /**
     * @param string[] $errors appended to
     * @return array{string[], (string|null)[], list<WindowSource>}
     */
    private static function parseWindows(mixed $windows, string $path, array &$errors): array
    {
        $titles = [];
        $hostnames = [];
        $sources = [];
        if (!is_array($windows) || !array_is_list($windows)) {
            $errors[] = $path;
            return [$titles, $hostnames, $sources];
        }
        foreach ($windows as $i => $window) {
            $title = is_array($window) ? ($window['title'] ?? null) : null;
            $hostname = is_array($window) && array_key_exists('hostname', $window) ? $window['hostname'] : false;
            $process = is_array($window) ? ($window['process'] ?? null) : null;
            if (!is_string($title) || $title === '') {
                $errors[] = "{$path}[$i].title";
            }
            if ($hostname !== null && !is_string($hostname)) {
                $errors[] = "{$path}[$i].hostname";
            }
            if (!is_string($process) || $process === '') {
                $errors[] = "{$path}[$i].process";
            }
            // Newer clients also send the program's path and a browser's page address.
            $programPath = is_array($window) ? ($window['path'] ?? null) : null;
            $url = is_array($window) ? ($window['url'] ?? null) : null;
            if ($programPath !== null && !is_string($programPath)) {
                $errors[] = "{$path}[$i].path";
            }
            if ($url !== null && !is_string($url)) {
                $errors[] = "{$path}[$i].url";
            }
            $titles[] = is_string($title) ? $title : '';
            $hostnames[] = is_string($hostname) ? $hostname : null;
            $sources[] = WindowSource::of(
                is_string($process) ? $process : null,
                is_string($programPath) ? $programPath : null,
                is_string($url) ? $url : null
            );
        }
        return [$titles, $hostnames, $sources];
    }
}
