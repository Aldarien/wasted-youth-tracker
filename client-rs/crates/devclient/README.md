# wyt-devclient

**Development and end-to-end test client. Not shipped, not part of the installer.**

Composes the real `wyt-service` library (enrollment, signed API client, HTTP transport, main loop,
enforcement core) with a scripted fake window source, an unprotected file key store and a
simulated clock, so the whole client can talk to a real server on Linux. `e2e/run.sh` (repo root)
drives it against the production server image; see `docs/e2e.md`.

```text
wyt-devclient enroll --server URL --token T [--data-dir DIR]
wyt-devclient run    [--ticks N] [--tick-seconds S] [--script FILE] [--data-dir DIR]
                     [--sid SID] [--account-name NAME]
wyt-devclient probe  config|tampered|replay|stale|unsigned [--data-dir DIR]
```

* `run` prints one JSON report: per tick the requests (path, HTTP status, error code, the windows
  sent and the limits answered) and the actions the enforcement core emitted.
* The window script is `{"ticks":[{"windows":[{"title":"..","process":".."}]}]}`; the last tick
  repeats. Without `--script` a built-in scenario is used (game title with a browser URL, an
  unclassified title, an ignored `explorer.exe`).
* The clock is real time plus `--tick-seconds` per tick (default 15), so grace periods pass
  without waiting. Keep `ticks * tick-seconds` under 240 (the server accepts +-300 s).
* `probe` sends hand-made signed requests for the negative cases: `tampered` (signature over
  another body), `replay` (same request twice), `stale` (timestamp 1000 s in the past),
  `unsigned`, and a plain signed `config`.
* The device key is stored **unprotected** in the data directory (`WYT_DATA_DIR` or `--data-dir`).

## Several accounts (P3-15)

`--script` also takes `{"accounts":[{"sid","name","ticks":[{"windows":[..]}],"logon_tick":0,
"logoff_tick":null,"disconnected":[from,to]}]}`: every account is logged on in its own fake session
(account *n* = session *n*+1), sees only its own windows, and is tracked together with the others.
`logon_tick` / `logoff_tick` (0-based) make accounts appear and disappear, `disconnected` marks
ticks in which its session has no display. The report adds `tracked` (the SIDs tracked in the
tick), `actions_by_account` and, per `/v1/rx` request, `account_sid`. `e2e/run.sh` uses it.
