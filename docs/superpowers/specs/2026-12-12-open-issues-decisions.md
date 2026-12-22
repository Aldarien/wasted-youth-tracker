# Open issues after parent API steps 1 to 4: decisions

Date: 2026-12-12. Status: **decided by an expert review (a skeptic and an architect, read-only), not yet
approved by the owner.** "Fix" items become tasks in the step 5 plan, part A. Evidence is in the code
references; nothing was run against a database.

| # | Issue | Decision |
|---|-------|----------|
| 1 | Block now "Forever" does not block today when today has its own minutes | **Fix** |
| 2 | Refused token attempts are not audited | Accept |
| 3 | 403 vs 404 reveals which action names exist | Accept |
| 4 | Token settings have no upper bounds | **Fix** (typo guard) |
| 5 | `approveTimeRequest` on a windows-only limit is refused | Accept |
| 6 | MCP shows API error messages outside `data` | Accept |
| 7 | `addUser` duplicate race gives a plain-text 500 | **Fix** |
| 8 | 32-character name limit counts characters, column holds 32 bytes | **Fix** |
| 9 | API 500s are plain text, not JSON | **Fix** |
| 10 | MCP CI path trigger for catalogue changes | Accept |
| 11 | Two test leftovers | Fix one, leave one |
| 12 | Dependency pinning | Add Dependabot, no digest pins |

## Fixes

### 1. Block now "Forever" must also zero today

`quickBlock` with `forever` writes only `minutes_day = 0` (`bootstrap/setups/services.php:695-702`), but
a day override wins over it (`TimeCalculationService.php:172`). `grantMinutes` and `approveTimeRequest`
write that override (`MinutesGrantService.php:57`), so "grant 15 minutes, then block forever" leaves
today open. The `forever` branch also sets today's minutes to 0 (`setMinutes(today, 0)`).
Test: grant, then forever, then today is zero and `minutes_day` is `'0'`. Fix the tooltip text
(`es.php:273`) and `docs/api/parent-v1.md` if they say otherwise. Hand-edited `minutes_<dow>` rows
are not covered (the console never writes them).

### 4. Upper bounds for token settings

Only a typo and garbage guard, not a security control: a manage token can already set `minutes_day` to
1440 or remove a limit. Maximums: `sample_interval_seconds` 300, `warn_seconds` 3600,
`grace_period_seconds` 3600, `kill_after_seconds` 600, `offline_grace_period_seconds` 3600,
`unassigned_daily_minutes` 1440, `minutes_day` 1440. The 1440 values come from the one-day rule
(`TimeCalculationService.php:124`); the seconds caps are a judgement, not derived from code. The
console form is left alone. Documented in `docs/api/parent-v1.md`.

### 7. `addUser` / `renameUser` duplicate race

`users.id` is the primary key (`DatabaseInitializer.php:26-32`), so the unique key exists. Keep the
pre-check. Catch the `PDOException` with `errorInfo[1] === 1062` around the write and rethrow it as
`InvalidArgumentException('That child already exists.')`. Test with a fake repository that throws a
1062; a different error still propagates. Not verified: that `PdoTransactionManager` rolls back and
rethrows the original exception (read it first).

### 8. Name length is bytes

The column is `VARCHAR(32)` in a latin1 table on a latin1 connection, so 32 bytes, and UTF-8 is stored
as raw bytes (`services.php:169`, `SchemaDefaults.php:7`). `mb_strlen` lets names that overflow pass
(a "Data too long" 500 in strict mode, silent truncation otherwise). Validate with `strlen($name) > 32`
and say so in the message. Tests: 16 × "é" passes, 17 × "é" fails, 9 emoji fail. The comment at
`UserManagementService.php:30` over-claims case-insensitivity: latin1_general_ci folds bytes, so it
holds for ASCII only. Moving to utf8mb4, or ASCII-only names, is a separate decision, not taken here.
Not verified: whether two distinct valid names can collide under the collation, and how names pass
through the old iso-8859-1 client protocol (`GetConfigAction.php:25`, `PostRxAction.php:36`).

### 9. JSON 500 for the Parent API

Any non-HTTP exception reaches `public/index.php:8-17` and answers plain text. Give
`HttpExceptionMiddleware` a logger; for parent-API paths only, catch `\Throwable`, log it, and answer
`ApiError::response(..., 500, 'internal_error', <fixed message>)` with `no-store`; no exception text in
the body. Other paths still rethrow. Extend `HttpExceptionMiddlewareTest`. Add `internal_error` to the
errors table of `docs/api/parent-v1.md`. The MCP client already copes with plain-text 500s.

### 11. Test leftovers

- `AdminServiceIntegrationTest::testTheTotalCanBeSwitchedOff...` (~lines 392-403): assert the two
  mappings exist before the `removeMapping` calls. Verify the default setup creates them.
- `mcp/tests/test_client.py` reading `client._http.timeout`: leave; a behavioural timeout test exists.

### 12. Dependabot

No dependency-update config exists. Add a weekly `.github/dependabot.yml`: github-actions, docker
(`/mcp`, `/server`), composer, npm, pip, minor and patch bumps grouped. No digest pins (without an
updater they freeze base-image security patches). `composer audit` already gates PHP. Not verified:
that Dependabot's pip support reads `mcp/constraints.txt`; if not, drop the pip entry and keep the
documented regeneration.

## Accepted as is

- **2. Refused attempts are not audited.** The audit bus is success-only by design
  (`AuditingCommandBus.php:15-17`), refusals are decided before a command exists
  (`LocalParentApi.php:55-68`), and `GET /actions` already tells a token what it may run. If wanted
  later: an application log line, not an audit row.
- **3. 403 vs 404.** The whole catalogue, including the "never" actions, is published in
  `docs/api/parent-v1.md`. Merging the codes would make errors worse for the assistant.
- **5. Windows-only `approveTimeRequest`.** The message already says to set its daily minutes first
  (`es.php:613`); the alert stays open and the parent can open a window with Set slots. A second
  meaning of "N more minutes" for windows-only limits has no evidence of need.
- **6. MCP error messages.** Every `throw new` under `server/src` and `server/bootstrap` was read: no
  400/404 on the POST path carries text from the child's computer (static sentences, or the caller's
  own input). The one message with a window title (`ClassificationService.php:29`) is reachable only
  from `/rx`. Not verified: repositories that throw other exception types; those become 500s, which the
  MCP replaces with a generic sentence.
- **10. CI trigger.** `server.yml` has no path filter and runs `ParentApiDocsTest`, so a catalogue
  change without a doc change fails there; a change with the doc change touches
  `docs/api/parent-v1.md`, which triggers `mcp.yml`. The chain is closed.
