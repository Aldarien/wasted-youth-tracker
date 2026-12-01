# v1 API contract fixtures

Shared test data for `docs/api/v1.md`. The PHP server replays it in
`server/tests/Integration/ApiContractFixturesTest.php`; the Rust client replays the same files in its tests
(P3-3.4), so both sides are checked against the same bytes.

| File | Endpoint | Cases |
|------|----------|-------|
| `enroll.json` | `POST /v1/enroll` | success, optional fields, unknown/used/expired token, key already enrolled, bad body, missing/forged signature, stale timestamp, replayed nonce |
| `config.json` | `GET /v1/config` | mapped, unassigned (with `default_limit`), untracked, custom process lists, missing `sid`, every auth error, tampered query, window edge |
| `rx.json` | `POST /v1/rx` | windows, empty list, UTF-8, unassigned, untracked, explicit mapping, second account on a shared PC, invalid bodies, tampered body, revoked device, replay |
| `rx-batch.json` | `POST /v1/rx` (offline batches) | recorded batch, replayed idempotency key, unassigned account, clock skew, sample too old, invalid batch. Not replayed by the Rust client yet (P3-10) |
| `uninstall.json` | `POST /v1/uninstall` | ok, forgiving code format, wrong / none issued / used / burned (all `uninstall_code_invalid`), expired, missing code, revoked device, unsigned. The Rust client replays it in `crates/service/tests/uninstall_fixture.rs` |
| `signature-vectors.json` | signing only | canonical strings and signatures (P1-5.7), including a batch body (`rx_post_batch`) |

**These are test keys.** The seed in each file is public; never use it outside tests.

## File format

```jsonc
{
  "now": 1767225600,                 // server time for every case (Unix seconds)
  "window_seconds": 300,
  "client": { "seed": "...", "public_key": "..." },   // Ed25519 test key, base64url
  "state": { ... },                  // server state shared by all cases of the file
  "cases": [
    {
      "name": "config_mapped",
      "description": "...",
      "state": { ... },              // optional: replaces the named top-level keys of the file state
      "request":  { "method": "GET", "target": "/v1/config?sid=S-1-5-21-1-2-3-1001",
                    "headers": { "X-WYT-Device": "1", "X-WYT-Timestamp": "...",
                                 "X-WYT-Nonce": "...", "X-WYT-Signature": "..." },
                    "body": "" },    // exact body string; what the signature covers
      "response": { "status": 200, "body": { ... } }
    }
  ]
}
```

- `target` is the signed request target (path plus `?query`). `body` is the exact string that was hashed.
- A case without `X-WYT-*` headers is deliberately unsigned (`signature_missing`).
- In `response.body`, the string `"*"` matches any string (used for human-readable `error.message`). Compare
  everything else exactly; object key order does not matter.
- `state` keys (server side only, the Rust client can ignore them): `users` (each gets the default total limit,
  ids assigned in order from 1), `global_config`, `user_config`, `limit_config` (by limit id), `devices`
  (`id`, `name`, `public_key` or null for a pending device, `default_user_id` (the first SID that reports is mapped to it), `revoked`),
  `accounts` (`device_id`, `sid`, `name`, `user_id` or null, `mode` tracked|untracked|unassigned),
  `enrollment_tokens` (plain `token`, stored hashed), `nonces` (already-seen nonces), `batch_keys` (`device_id`, `key`,
  `expires_at`: idempotency keys already used by a device), `uninstall_codes` (`device_id`, plain `code`, `expires_at`,
  `failed_attempts`, `used_at`; stored hashed as `sha256("<device_id>:<normalized code>")`).

## Replaying in the Rust client (P3-3.4)

For each case, with the clock frozen at `now`:

1. **Signer check.** Load `client.seed` as the signing key. Feed the case's method, `target`, `body`,
   timestamp and nonce (take them from `request.headers`) to the client's signer, with the nonce generator
   and clock stubbed. The produced `X-WYT-Signature` must equal the fixture's, byte for byte (Ed25519 is
   deterministic). Skip cases with no `X-WYT-Signature`.
2. **Request check.** Build the request with the client code (for example `enroll` or `fetch_config` with
   the case's input) against a mock transport and assert method, target and headers match `request`.
   Compare the JSON body semantically, not as text; the signature in step 1 is over the fixture's
   own `body` string.
3. **Response check.** Have the mock transport answer with `response.status` and `response.body`
   (replace `"*"` by any text). Assert the client returns the same typed result: parsed settings or limits
   for 200/201, and the error `code` mapped to the client's error type for 4xx. In particular
   `timestamp_out_of_window` must expose `details.server_time` for clock-offset correction, and
   `device_revoked` must be treated as a failed request, not as offline.

`signature-vectors.json` covers the signer on its own; these files add the request and response shapes.

## Regenerating

Signatures and hashes are computed by `server/scripts/generate-contract-fixtures.php` from the cases written in
that script. It needs PHP with sodium only (key, clock and nonces are fixed, so output is reproducible):

```powershell
docker run --rm -v "${PWD}:/w" -w /w php:8.4-cli php server/scripts/generate-contract-fixtures.php
```

After changing a fixture or the API, regenerate, then run `server/scripts/test-gate.sh`. If you change an
expected response by hand in the script, the replay test tells you whether the server agrees.
