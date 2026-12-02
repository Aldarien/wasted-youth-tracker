<?php

/**
 * Regenerates docs/api/fixtures/{enroll,config,rx,rx-batch,uninstall}.json (P2-4).
 *
 * The cases (state, request, expected response) are written below; this script only adds what
 * cannot be written by hand: the Ed25519 signatures and the body hashes. Keys, clock and nonces
 * are fixed so the output is byte-for-byte reproducible. TEST KEYS ONLY.
 *
 * Needs only PHP with ext-sodium (no composer, no database):
 *   docker run --rm -v "$PWD:/w" -w /w php:8.4-cli php server/scripts/generate-contract-fixtures.php
 */

const NOW = 1767225600;
const WINDOW = 300;

$vectors = json_decode((string) file_get_contents(__DIR__ . '/../../docs/api/fixtures/signature-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
$b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
$unb64 = static fn (string $text): string => (string) base64_decode(strtr($text, '-_', '+/'), true);

$client = [
    'seed' => $vectors['keypair']['seed'],
    'public_key' => $vectors['keypair']['public_key'],
    'secret_key' => $unb64($vectors['keypair']['secret_key']),
];
$other = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x09", 32)));

/** Deterministic 16-byte nonce number $n. */
$nonce = static fn (int $n): string => $b64(str_repeat(chr($n), 16));
/** Deterministic 32-byte enrollment token number $n. */
$token = static fn (int $n): string => $b64(str_repeat(chr(0x40 + $n), 32));

/**
 * @param array<string, mixed> $c name, description, method, target, body, device (header id|null),
 *        nonce (int), timestamp (int, default NOW), signer ('client'|'other'|'none'),
 *        sign_body (signed instead of the sent body, to model tampering), response, state
 * @return array<string, mixed>
 */
$build = static function (array $c) use ($client, $other, $nonce, $b64): array {
    $body = $c['body'] ?? '';
    $timestamp = (string) ($c['timestamp'] ?? NOW);
    $nonceValue = $nonce($c['nonce']);
    $headers = [];
    if (($c['device'] ?? null) !== null) {
        $headers['X-WYT-Device'] = (string) $c['device'];
    }
    $signer = $c['signer'] ?? 'client';
    if ($signer !== 'none') {
        $canonical = implode("\n", [
            'WYT-V1', $c['method'], $c['sign_target'] ?? $c['target'], $timestamp, $nonceValue, hash('sha256', $c['sign_body'] ?? $body),
        ]);
        $secret = $signer === 'client' ? $client['secret_key'] : $other;
        $headers['X-WYT-Timestamp'] = $timestamp;
        $headers['X-WYT-Nonce'] = $nonceValue;
        $headers['X-WYT-Signature'] = $b64(sodium_crypto_sign_detached($canonical, $secret));
    }
    $case = ['name' => $c['name'], 'description' => $c['description']];
    if (isset($c['state'])) {
        $case['state'] = $c['state'];
    }
    $case['request'] = ['method' => $c['method'], 'target' => $c['target'], 'headers' => $headers, 'body' => $body];
    $case['response'] = $c['response'];
    return $case;
};

$error = static fn (int $status, string $code, ?array $details = null): array => [
    'status' => $status,
    'body' => ['error' => ['code' => $code, 'message' => '*'] + ($details === null ? [] : ['details' => $details])],
];

$enrolledDevice = ['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => 'kevin', 'revoked' => false];
$pendingDevice = ['id' => 1, 'name' => 'Kevin PC', 'public_key' => null, 'default_user_id' => 'kevin', 'revoked' => false];
$sid = 'S-1-5-21-1-2-3-1001';

$enrollBody = static fn (string $tok, array $extra = []): string => json_encode(
    $extra + ['token' => $tok, 'public_key' => $client['public_key'], 'device_name' => 'KEVIN-PC', 'client_version' => '0.1.0'],
    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
);
$enrollState = [
    'users' => ['kevin'],
    'devices' => [$pendingDevice],
    'enrollment_tokens' => [
        ['token' => $token(1), 'device_id' => 1, 'expires_at' => NOW + 3600, 'used_at' => null],
    ],
];
$enroll = static fn (array $c): array => $c + ['method' => 'POST', 'target' => '/v1/enroll', 'device' => null];

$files = [];

$files['enroll'] = [
    'description' => 'POST /v1/enroll (docs/api/v1.md section 4.1). Signed with the new key, no X-WYT-Device header.',
    'state' => $enrollState,
    'cases' => array_map($build, [
        $enroll([
            'name' => 'enroll_ok', 'description' => 'A valid token and proof of possession register the key.',
            'nonce' => 1, 'body' => $enrollBody($token(1)),
            'response' => ['status' => 201, 'body' => ['device_id' => 1, 'server_time' => NOW]],
        ]),
        $enroll([
            'name' => 'enroll_without_optional_fields', 'description' => 'device_name and client_version are optional.',
            'nonce' => 2, 'body' => json_encode(['token' => $token(1), 'public_key' => $client['public_key']], JSON_THROW_ON_ERROR),
            'response' => ['status' => 201, 'body' => ['device_id' => 1, 'server_time' => NOW]],
        ]),
        $enroll([
            'name' => 'enroll_unknown_token', 'description' => 'A token the server never issued.',
            'nonce' => 3, 'body' => $enrollBody($token(9)),
            'response' => $error(403, 'token_invalid'),
        ]),
        $enroll([
            'name' => 'enroll_used_token', 'description' => 'A burned token is token_invalid, same as an unknown one.',
            'nonce' => 4, 'body' => $enrollBody($token(1)),
            'state' => ['enrollment_tokens' => [['token' => $token(1), 'device_id' => 1, 'expires_at' => NOW + 3600, 'used_at' => NOW - 60]]],
            'response' => $error(403, 'token_invalid'),
        ]),
        $enroll([
            'name' => 'enroll_expired_token', 'description' => 'The token is past its 24 hour expiry.',
            'nonce' => 5, 'body' => $enrollBody($token(1)),
            'state' => ['enrollment_tokens' => [['token' => $token(1), 'device_id' => 1, 'expires_at' => NOW - 1, 'used_at' => null]]],
            'response' => $error(403, 'token_expired'),
        ]),
        $enroll([
            'name' => 'enroll_key_already_enrolled', 'description' => 'Another device already owns this public key.',
            'nonce' => 6, 'body' => $enrollBody($token(1)),
            'state' => [
                'devices' => [
                    ['id' => 1, 'name' => 'Pending', 'public_key' => null, 'default_user_id' => null, 'revoked' => false],
                    ['id' => 2, 'name' => 'Old PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false],
                ],
            ],
            'response' => $error(409, 'key_already_enrolled'),
        ]),
        $enroll([
            'name' => 'enroll_bad_public_key', 'description' => 'public_key must be 32 bytes of unpadded base64url.',
            'nonce' => 7, 'body' => $enrollBody($token(1), ['public_key' => 'c2hvcnQ']),
            'response' => $error(400, 'invalid_request', ['fields' => ['public_key']]),
        ]),
        $enroll([
            'name' => 'enroll_missing_token', 'description' => 'token is required.',
            'nonce' => 8, 'body' => json_encode(['public_key' => $client['public_key']], JSON_THROW_ON_ERROR),
            'response' => $error(400, 'invalid_request', ['fields' => ['token']]),
        ]),
        $enroll([
            'name' => 'enroll_signature_missing', 'description' => 'No X-WYT-* headers at all.',
            'nonce' => 9, 'body' => $enrollBody($token(1)), 'signer' => 'none',
            'response' => $error(401, 'signature_missing'),
        ]),
        $enroll([
            'name' => 'enroll_proof_of_possession_fails', 'description' => 'Signed with a key other than the one being enrolled.',
            'nonce' => 10, 'body' => $enrollBody($token(1)), 'signer' => 'other',
            'response' => $error(401, 'bad_signature'),
        ]),
        $enroll([
            'name' => 'enroll_timestamp_too_old', 'description' => 'Timestamp 301 seconds before server time; the error carries server_time.',
            'nonce' => 11, 'body' => $enrollBody($token(1)), 'timestamp' => NOW - WINDOW - 1,
            'response' => $error(401, 'timestamp_out_of_window', ['server_time' => NOW]),
        ]),
        $enroll([
            'name' => 'enroll_nonce_replayed', 'description' => 'The same nonce was already used for an enrollment inside the window.',
            'nonce' => 12, 'body' => $enrollBody($token(1)),
            'state' => ['nonces' => [['device_id' => 0, 'nonce' => $nonce(12), 'expires_at' => NOW + 100]]],
            'response' => $error(401, 'nonce_replayed'),
        ]),
    ]),
];

$configState = [
    'users' => ['kevin'],
    'user_config' => ['kevin' => ['grace_period_seconds' => '45']],
    'global_config' => ['warn_seconds' => '120'],
    'devices' => [$enrolledDevice],
];
$config = static fn (array $c): array => $c + ['method' => 'GET', 'target' => '/v1/config?sid=' . $sid, 'device' => 1];
$configSettings = ['sample_interval_seconds' => 15, 'grace_period_seconds' => 45, 'kill_after_seconds' => 10, 'offline_grace_period_seconds' => 60, 'warn_seconds' => 120];
$ignore = ['explorer.exe', 'AutoHotkey.exe', 'Wasted Youth Tracker.exe', 'LogiOverlay.exe'];
// Block and allow lists and what happens at the end of the time: empty/none unless configured.
$access = ['block_sites' => [], 'allow_sites' => [], 'block_apps' => [], 'allow_apps' => [], 'except_sites' => [], 'except_apps' => [], 'only_allowed_sites' => false, 'only_allowed_apps' => false, 'expires_at' => null];
$enforcement = ['time_up' => 'none', 'on_return' => 'none', 'total_limit_id' => null];

$files['config'] = [
    'description' => 'GET /v1/config (docs/api/v1.md section 4.2). Signed by an enrolled device.',
    'state' => $configState,
    'cases' => array_map($build, [
        $config([
            'name' => 'config_mapped', 'description' => 'Device with a child: the child\'s override wins over the global value.',
            'nonce' => 1,
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'settings' => $configSettings,
                'ignore_processes' => $ignore, 'watch_processes' => [], 'access' => $access, 'enforcement' => $enforcement,
            ]],
        ]),
        $config([
            'name' => 'config_unassigned_device', 'description' => 'An account no parent has decided about gets the global values, status unassigned and the default daily allowance (global key unassigned_daily_minutes, default 30 = 1800 s).',
            'nonce' => 2,
            'state' => ['devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]]],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'unassigned', 'default_limit' => ['daily_seconds' => 1800]],
                'settings' => array_replace($configSettings, ['grace_period_seconds' => 30]),
                'ignore_processes' => $ignore, 'watch_processes' => [], 'access' => $access, 'enforcement' => $enforcement,
            ]],
        ]),
        $config([
            'name' => 'config_unassigned_custom_allowance', 'description' => 'unassigned_daily_minutes changes the allowance the client enforces.',
            'nonce' => 20,
            'state' => [
                'devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]],
                'global_config' => ['warn_seconds' => '120', 'unassigned_daily_minutes' => '45'],
            ],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'unassigned', 'default_limit' => ['daily_seconds' => 2700]],
                'settings' => array_replace($configSettings, ['grace_period_seconds' => 30]),
                'ignore_processes' => $ignore, 'watch_processes' => [], 'access' => $access, 'enforcement' => $enforcement,
            ]],
        ]),
        $config([
            'name' => 'config_untracked_account', 'description' => 'A parent / untracked account gets the global values, status untracked and no default limit.',
            'nonce' => 21,
            'state' => [
                'devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]],
                'accounts' => [['device_id' => 1, 'sid' => $sid, 'name' => 'mum', 'user_id' => null, 'mode' => 'untracked']],
            ],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'untracked'],
                'settings' => array_replace($configSettings, ['grace_period_seconds' => 30]),
                'ignore_processes' => $ignore, 'watch_processes' => [], 'access' => $access, 'enforcement' => $enforcement,
            ]],
        ]),
        $config([
            'name' => 'config_custom_process_lists', 'description' => 'Configured ignore and watch processes replace the defaults.',
            'nonce' => 3,
            'state' => ['global_config' => ['warn_seconds' => '120', 'ignore_process' => 'foo.exe', 'watch_process1' => 'spotify.exe=Spotify (no window)']],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'settings' => $configSettings,
                'ignore_processes' => ['foo.exe'], 'watch_processes' => [['process' => 'spotify.exe', 'title' => 'Spotify (no window)']], 'access' => $access, 'enforcement' => $enforcement,
            ]],
        ]),
        $config([
            'name' => 'config_missing_sid', 'description' => 'The sid query parameter is required (and part of the signed path).',
            'nonce' => 4, 'target' => '/v1/config',
            'response' => $error(400, 'invalid_request', ['fields' => ['sid']]),
        ]),
        $config([
            'name' => 'config_signature_missing', 'description' => 'Unsigned request.',
            'nonce' => 5, 'signer' => 'none', 'device' => null,
            'response' => $error(401, 'signature_missing'),
        ]),
        $config([
            'name' => 'config_unknown_device', 'description' => 'X-WYT-Device names a device that does not exist.',
            'nonce' => 6, 'device' => 99,
            'response' => $error(401, 'unknown_device'),
        ]),
        $config([
            'name' => 'config_revoked_device', 'description' => 'A revoked device is rejected even with a valid signature.',
            'nonce' => 7,
            'state' => ['devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => 'kevin', 'revoked' => true]]],
            'response' => $error(401, 'device_revoked'),
        ]),
        $config([
            'name' => 'config_bad_signature', 'description' => 'Signed by a different key.',
            'nonce' => 8, 'signer' => 'other',
            'response' => $error(401, 'bad_signature'),
        ]),
        $config([
            'name' => 'config_query_tampered', 'description' => 'The query was changed after signing, so the signature no longer matches.',
            'nonce' => 9, 'target' => '/v1/config?sid=S-1-5-21-9-9-9-1001',
            'response' => $error(401, 'bad_signature'),
            'sign_target' => '/v1/config?sid=' . $sid,
        ]),
        $config([
            'name' => 'config_timestamp_too_new', 'description' => 'Timestamp 301 seconds ahead of server time.',
            'nonce' => 10, 'timestamp' => NOW + WINDOW + 1,
            'response' => $error(401, 'timestamp_out_of_window', ['server_time' => NOW]),
        ]),
        $config([
            'name' => 'config_timestamp_at_window_edge', 'description' => 'Exactly 300 seconds old is still accepted.',
            'nonce' => 11, 'timestamp' => NOW - WINDOW,
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'settings' => $configSettings,
                'ignore_processes' => $ignore, 'watch_processes' => [], 'access' => $access, 'enforcement' => $enforcement,
            ]],
        ]),
        $config([
            'name' => 'config_nonce_replayed', 'description' => 'The device already used this nonce inside the window.',
            'nonce' => 12,
            'state' => ['nonces' => [['device_id' => 1, 'nonce' => $nonce(12), 'expires_at' => NOW + 100]]],
            'response' => $error(401, 'nonce_replayed'),
        ]),
    ]),
];

$rxBody = static fn (array $windows, string $name = 'kevin'): string => json_encode(
    ['account' => ['sid' => $sid, 'name' => $name], 'last_error' => '', 'windows' => $windows],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
$rxBodyFor = static fn (string $accountSid, string $name, array $windows): string => json_encode(
    ["account" => ["sid" => $accountSid, "name" => $name], "last_error" => "", "windows" => $windows],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
$batchBody = static fn (string $key, array $samples): string => json_encode(
    [
        'account' => ['sid' => $sid, 'name' => 'kevin'], 'last_error' => '', 'idempotency_key' => $key,
        'samples' => array_map(static fn (array $s): array => ['ts' => $s[0], 'windows' => $s[1]], $samples),
    ],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
$notepad = ['title' => 'Notepad', 'hostname' => null, 'process' => 'notepad.exe'];
$youtube = ['title' => 'YouTube - Mozilla Firefox', 'hostname' => 'www.youtube.com', 'process' => 'firefox.exe'];
$rx = static fn (array $c): array => $c + ['method' => 'POST', 'target' => '/v1/rx', 'device' => 1];
$rxState = [
    'users' => ['kevin'],
    'limit_config' => ['1' => ['minutes_day' => '60']],
    'devices' => [$enrolledDevice],
];
$totalLimit = ['id' => 1, 'name' => 'Total', 'locked' => false, 'remaining_seconds' => 3600, 'total_seconds' => 3600, 'current_slot' => null, 'next_slot' => null];

$files['rx'] = [
    'description' => 'POST /v1/rx (docs/api/v1.md section 4.3). The child is resolved from (device, account SID) via the parent-edited account mapping.',
    'state' => $rxState,
    'cases' => array_map($build, [
        $rx([
            'name' => 'rx_two_windows', 'description' => 'Every window counts against the child\'s limits; windows[] mirrors the request order.',
            'nonce' => 1, 'body' => $rxBody([$youtube, $notepad]),
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'limits' => [$totalLimit],
                'windows' => [['limit_ids' => [1]], ['limit_ids' => [1]]],
            ]],
        ]),
        $rx([
            'name' => 'rx_no_windows', 'description' => 'An empty window list still returns the limits.',
            'nonce' => 2, 'body' => $rxBody([]),
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'limits' => [$totalLimit], 'windows' => [],
            ]],
        ]),
        $rx([
            'name' => 'rx_utf8_titles', 'description' => 'Titles are UTF-8; the account name never selects the child.',
            'nonce' => 3,
            'body' => $rxBody([['title' => 'Canción – Ñandú ✓', 'hostname' => null, 'process' => 'spotify.exe']], 'someone-else'),
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'limits' => [$totalLimit],
                'windows' => [['limit_ids' => [1]]],
            ]],
        ]),
        $rx([
            'name' => 'rx_unassigned_device', 'description' => 'An account no parent has decided about (first sight) gets no limits and nothing is recorded.',
            'nonce' => 4, 'body' => $rxBody([$youtube, $notepad]),
            'state' => ['devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]]],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'unassigned'], 'limits' => [],
                'windows' => [['limit_ids' => []], ['limit_ids' => []]],
            ]],
        ]),
        $rx([
            'name' => 'rx_untracked_account', 'description' => 'A parent / untracked account is accepted: no limits, nothing recorded.',
            'nonce' => 20, 'body' => $rxBody([$notepad]),
            'state' => [
                'devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]],
                'accounts' => [['device_id' => 1, 'sid' => $sid, 'name' => 'kevin', 'user_id' => null, 'mode' => 'untracked']],
            ],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'untracked'], 'limits' => [],
                'windows' => [['limit_ids' => []]],
            ]],
        ]),
        $rx([
            'name' => 'rx_mapped_account', 'description' => 'A SID a parent mapped to a child is recorded for that child, whatever the device default is.',
            'nonce' => 21, 'body' => $rxBody([$notepad]),
            'state' => [
                'devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]],
                'accounts' => [['device_id' => 1, 'sid' => $sid, 'name' => 'kevin', 'user_id' => 'kevin', 'mode' => 'tracked']],
            ],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'], 'limits' => [$totalLimit],
                'windows' => [['limit_ids' => [1]]],
            ]],
        ]),
        $rx([
            'name' => 'rx_second_account_on_shared_pc', 'description' => 'Another Windows account on a PC that already has a mapped account starts unassigned: one account per child.',
            'nonce' => 22, 'body' => $rxBodyFor('S-1-5-21-1-2-3-1002', 'guest', [$notepad]),
            'state' => [
                'accounts' => [['device_id' => 1, 'sid' => $sid, 'name' => 'kevin', 'user_id' => 'kevin', 'mode' => 'tracked']],
            ],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'unassigned'], 'limits' => [],
                'windows' => [['limit_ids' => []]],
            ]],
        ]),
        $rx([
            'name' => 'rx_invalid_body', 'description' => 'Missing account, last_error and windows; details.fields lists the JSON paths.',
            'nonce' => 5, 'body' => '{"foo":1}',
            'response' => $error(400, 'invalid_request', ['fields' => ['account.sid', 'account.name', 'last_error', 'windows']]),
        ]),
        $rx([
            'name' => 'rx_window_missing_process', 'description' => 'Each window needs title and process.',
            'nonce' => 6,
            'body' => json_encode(['account' => ['sid' => $sid, 'name' => 'kevin'], 'last_error' => '', 'windows' => [['title' => 'x', 'hostname' => null]]], JSON_THROW_ON_ERROR),
            'response' => $error(400, 'invalid_request', ['fields' => ['windows[0].process']]),
        ]),
        $rx([
            'name' => 'rx_body_tampered', 'description' => 'The body differs from what was signed.',
            'nonce' => 7, 'body' => $rxBody([$notepad]), 'sign_body' => $rxBody([$youtube]),
            'response' => $error(401, 'bad_signature'),
        ]),
        $rx([
            'name' => 'rx_revoked_device', 'description' => 'Revoked devices cannot report activity.',
            'nonce' => 8, 'body' => $rxBody([$notepad]),
            'state' => ['devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => 'kevin', 'revoked' => true]]],
            'response' => $error(401, 'device_revoked'),
        ]),
        $rx([
            'name' => 'rx_nonce_replayed', 'description' => 'Replaying a captured request is rejected.',
            'nonce' => 9, 'body' => $rxBody([$notepad]),
            'state' => ['nonces' => [['device_id' => 1, 'nonce' => $nonce(9), 'expires_at' => NOW + 100]]],
            'response' => $error(401, 'nonce_replayed'),
        ]),
    ]),
];

// Offline batches live in their own file: the Rust client replays rx.json case by case and has no
// batch support until P3-10, which will add its own replay of this file.
$files['rx-batch'] = [
    'description' => 'POST /v1/rx offline batches (docs/api/v1.md section 4.3, "Offline batches"): idempotency key, client timestamps, clock skew limits (120 s ahead, 3 days old).',
    'state' => $rxState,
    'cases' => array_map($build, [
        $rx([
            'name' => 'rx_batch_three_samples', 'description' => 'An offline batch of samples at NOW-30, NOW-15 and NOW. They are recorded at their own timestamps (the fixture clock is 00:00 UTC, so the earlier ones fall on the previous day and today stays at 3600); windows[] mirrors the last sample.',
            'nonce' => 30, 'body' => $batchBody('batch-fixture-0001', [[NOW - 30, [$notepad]], [NOW - 15, [$notepad]], [NOW, [$notepad]]]),
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'],
                'limits' => [$totalLimit],
                'windows' => [['limit_ids' => [1]]],
                'batch' => ['id' => 'batch-fixture-0001', 'accepted' => 3, 'skipped' => 0, 'duplicate' => false],
            ]],
        ]),
        $rx([
            'name' => 'rx_batch_replayed', 'description' => 'The same idempotency key again (the client lost the response): nothing is recorded, the current limits come back and windows is empty.',
            'nonce' => 31, 'body' => $batchBody('batch-fixture-0002', [[NOW - 30, [$notepad]], [NOW, [$notepad]]]),
            'state' => ['batch_keys' => [['device_id' => 1, 'key' => 'batch-fixture-0002', 'expires_at' => NOW + 345600]]],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'mapped'],
                'limits' => [$totalLimit],
                'windows' => [],
                'batch' => ['id' => 'batch-fixture-0002', 'accepted' => 0, 'skipped' => 0, 'duplicate' => true],
            ]],
        ]),
        $rx([
            'name' => 'rx_batch_unassigned', 'description' => 'A batch for an unassigned account records nothing; every sample counts as skipped.',
            'nonce' => 32, 'body' => $batchBody('batch-fixture-0003', [[NOW - 15, [$notepad]], [NOW, [$notepad]]]),
            'state' => ['devices' => [['id' => 1, 'name' => 'Kevin PC', 'public_key' => $client['public_key'], 'default_user_id' => null, 'revoked' => false]]],
            'response' => ['status' => 200, 'body' => [
                'server_time' => NOW, 'account' => ['status' => 'unassigned'], 'limits' => [],
                'windows' => [['limit_ids' => []]],
                'batch' => ['id' => 'batch-fixture-0003', 'accepted' => 0, 'skipped' => 2, 'duplicate' => false],
            ]],
        ]),
        $rx([
            'name' => 'rx_batch_clock_skew', 'description' => 'A sample more than 120 s ahead of the server clock rejects the whole batch.',
            'nonce' => 33, 'body' => $batchBody('batch-fixture-0004', [[NOW - 15, [$notepad]], [NOW + 121, [$notepad]]]),
            'response' => $error(400, 'clock_skew', ['server_time' => NOW, 'max_skew_seconds' => 120, 'field' => 'samples[1].ts']),
        ]),
        $rx([
            'name' => 'rx_batch_sample_too_old', 'description' => 'A sample older than 3 days (259200 s) rejects the whole batch.',
            'nonce' => 34, 'body' => $batchBody('batch-fixture-0005', [[NOW - 259201, [$notepad]]]),
            'response' => $error(400, 'sample_too_old', ['server_time' => NOW, 'max_age_seconds' => 259200, 'field' => 'samples[0].ts']),
        ]),
        $rx([
            'name' => 'rx_batch_invalid', 'description' => 'Bad key, windows next to samples, out-of-order timestamps; details.fields lists the paths.',
            'nonce' => 35,
            'body' => json_encode([
                'account' => ['sid' => $sid, 'name' => 'kevin'], 'last_error' => '', 'idempotency_key' => 'short', 'windows' => [],
                'samples' => [['ts' => NOW, 'windows' => []], ['ts' => NOW - 1, 'windows' => []]],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'response' => $error(400, 'invalid_request', ['fields' => ['idempotency_key', 'windows', 'samples[1].ts']]),
        ]),
    ]),
];

// POST /v1/uninstall (P3-12.6): a parent-issued code, redeemed by the device itself.
$uninstallCode = 'K7QM2-9XWPD';
$uninstallBody = static fn (string $code): string => json_encode(['code' => $code], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$liveCode = ['device_id' => 1, 'code' => $uninstallCode, 'expires_at' => NOW + 1200, 'failed_attempts' => 0, 'used_at' => null];
$uninstall = static fn (array $c): array => $c + ['method' => 'POST', 'target' => '/v1/uninstall', 'device' => 1];
$files['uninstall'] = [
    'description' => 'POST /v1/uninstall (docs/api/v1.md section 4.4). Signed by the enrolled device; the code was issued for it by a parent.',
    'state' => ['users' => ['kevin'], 'devices' => [$enrolledDevice], 'uninstall_codes' => [$liveCode]],
    'cases' => array_map($build, [
        $uninstall([
            'name' => 'uninstall_ok', 'description' => 'The live code of this device: accepted, the device is revoked afterwards.',
            'nonce' => 1, 'body' => $uninstallBody($uninstallCode),
            'response' => ['status' => 200, 'body' => ['ok' => true]],
        ]),
        $uninstall([
            'name' => 'uninstall_code_is_forgiving', 'description' => 'Case, spaces and dashes in the typed code do not matter.',
            'nonce' => 2, 'body' => $uninstallBody(' k7qm2 9xwpd '),
            'response' => ['status' => 200, 'body' => ['ok' => true]],
        ]),
        $uninstall([
            'name' => 'uninstall_wrong_code', 'description' => 'A code that does not match. Counts as a failed attempt (5 burn the code).',
            'nonce' => 3, 'body' => $uninstallBody('AAAAA-AAAAA'),
            'response' => $error(403, 'uninstall_code_invalid'),
        ]),
        $uninstall([
            'name' => 'uninstall_no_code_issued', 'description' => 'No code was issued for this device: the same answer as a wrong code.',
            'nonce' => 4, 'body' => $uninstallBody($uninstallCode),
            'state' => ['uninstall_codes' => []],
            'response' => $error(403, 'uninstall_code_invalid'),
        ]),
        $uninstall([
            'name' => 'uninstall_used_code', 'description' => 'The code was already redeemed.',
            'nonce' => 5, 'body' => $uninstallBody($uninstallCode),
            'state' => ['uninstall_codes' => [['used_at' => NOW - 60] + $liveCode]],
            'response' => $error(403, 'uninstall_code_invalid'),
        ]),
        $uninstall([
            'name' => 'uninstall_burned_code', 'description' => 'Five wrong attempts burned the code; even the right one is refused.',
            'nonce' => 6, 'body' => $uninstallBody($uninstallCode),
            'state' => ['uninstall_codes' => [['failed_attempts' => 5] + $liveCode]],
            'response' => $error(403, 'uninstall_code_invalid'),
        ]),
        $uninstall([
            'name' => 'uninstall_expired_code', 'description' => 'The right code, but more than 30 minutes after it was issued.',
            'nonce' => 7, 'body' => $uninstallBody($uninstallCode),
            'state' => ['uninstall_codes' => [['expires_at' => NOW - 1] + $liveCode]],
            'response' => $error(403, 'uninstall_code_expired'),
        ]),
        $uninstall([
            'name' => 'uninstall_missing_code', 'description' => 'code is required.',
            'nonce' => 8, 'body' => '{}',
            'response' => $error(400, 'invalid_request', ['fields' => ['code']]),
        ]),
        $uninstall([
            'name' => 'uninstall_revoked_device', 'description' => 'A revoked device cannot redeem anything.',
            'nonce' => 9, 'body' => $uninstallBody($uninstallCode),
            'state' => ['devices' => [['revoked' => true] + $enrolledDevice]],
            'response' => $error(401, 'device_revoked'),
        ]),
        $uninstall([
            'name' => 'uninstall_unsigned', 'description' => 'Without X-WYT-Timestamp, Nonce and Signature the request is refused.',
            'nonce' => 10, 'body' => $uninstallBody($uninstallCode), 'signer' => 'none',
            'response' => $error(401, 'signature_missing'),
        ]),
    ]),
];

foreach ($files as $name => $file) {
    $document = [
        'description' => $file['description'] . ' TEST KEYS ONLY. Regenerate with server/scripts/generate-contract-fixtures.php.',
        'now' => NOW,
        'window_seconds' => WINDOW,
        'client' => ['seed' => $client['seed'], 'public_key' => $client['public_key']],
    ] + (isset($file['state']) ? ['state' => $file['state']] : []) + ['cases' => $file['cases']];
    $path = __DIR__ . '/../../docs/api/fixtures/' . $name . '.json';
    file_put_contents($path, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    echo "wrote $path (" . count($file['cases']) . " cases)\n";
}
