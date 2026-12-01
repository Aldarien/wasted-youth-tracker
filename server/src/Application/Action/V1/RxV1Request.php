<?php

namespace Zieren\WYT\Application\Action\V1;

/**
 * Validated body of POST /v1/rx (docs/api/v1.md section 4.3).
 */
final class RxV1Request
{
    public const MAX_BODY_BYTES = 262144;
    /** Width of device_accounts.windows_sid. */
    public const MAX_SID_BYTES = 184;

    /**
     * @param string[] $titles
     * @param (string|null)[] $hostnames
     * @param string[] $processes
     */
    private function __construct(
        public readonly string $sid,
        public readonly string $accountName,
        public readonly string $lastError,
        public readonly array $titles,
        public readonly array $hostnames,
        public readonly array $processes
    ) {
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

        $titles = [];
        $hostnames = [];
        $processes = [];
        $windows = $data['windows'] ?? null;
        if (!is_array($windows) || !array_is_list($windows)) {
            $errors[] = 'windows';
        } else {
            foreach ($windows as $i => $window) {
                $title = is_array($window) ? ($window['title'] ?? null) : null;
                $hostname = is_array($window) && array_key_exists('hostname', $window) ? $window['hostname'] : false;
                $process = is_array($window) ? ($window['process'] ?? null) : null;
                if (!is_string($title) || $title === '') {
                    $errors[] = "windows[$i].title";
                }
                if ($hostname !== null && !is_string($hostname)) {
                    $errors[] = "windows[$i].hostname";
                }
                if (!is_string($process) || $process === '') {
                    $errors[] = "windows[$i].process";
                }
                $titles[] = is_string($title) ? $title : '';
                $hostnames[] = is_string($hostname) ? $hostname : null;
                $processes[] = is_string($process) ? $process : '';
            }
        }

        if ($errors) {
            return $errors;
        }
        return new self((string) $sid, mb_substr(trim((string) $name), 0, 256), (string) $lastError, $titles, $hostnames, $processes);
    }
}
