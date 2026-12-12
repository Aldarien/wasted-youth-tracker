# Parent API step 5: pages on the shared path, plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax. Tasks within a part are ordered; each task is its own commit series and can be merged on its own.

**Goal:** One path for every parent read and write, so a page and the API can no longer say different things, and a test that keeps it so.

**Architecture:** Writes already share the action catalogue; step 5 makes the web POSTs call `ParentApi::perform(Caller::parent(), ...)`. Reads move onto the API readers page by page (approach A of the expert review): the API carries raw facts only, and formatting, translation and chart drawing stay in Twig and one presenter. An architecture test with a shrinking baseline guards the result.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI, Twig, PHPUnit. Tests only through `server/scripts/test-gate.sh`.

**Spec:** `docs/superpowers/specs/2026-12-10-parent-api-and-mcp-design.md` (step 5). Fixes decided in `docs/superpowers/specs/2026-12-12-open-issues-decisions.md`.

**Expert inputs (not committed):** page inventory, architect, craftsman and skeptic reports from 2026-12-12. The skeptic argues against moving the two large pages; that is the open decision below.

## Decision needed from the owner before Part C

Part C moves the reads of every page. The architect recommends all of it (the spec says step 5 is not optional). The skeptic recommends stopping after the small pages: the data is already built once for most pages, four of the six "API gaps" are presentation, and `/` and `/children/{id}` would put about 25 HTML-asserting test classes at risk for a one-family app. **Recommendation: do Parts A and B, then C1 to C3, and decide on C4 and C5 after seeing what C1 to C3 cost.** Parts A and B do not depend on the decision.

## Global Constraints

- Existing UI tests pass **unchanged**: `git diff` of `server/tests` for a step shows additions only. The one allowed edit is the positional constructor calls in `AdminViewTest.php` (lines 70, 100, 116, 133, 148); new constructor parameters are trailing and optional.
- The API gets a field only when it is a raw fact an MCP client would also want. No translated text, formatted time or SVG geometry in the API.
- The web keeps its own routes, CSRF and session. Do not route `AlertBanner` (Twig global, runs on every page, swallows `Throwable`) through `ParentApi`; memoize it.
- Login, logout, setup, device add, uninstall codes, tokens, client download, `/config`, `/metrics`, `/ready`, `/rx` and `/v1` stay outside (one-time secrets, other auth, other clients).
- `Caller::parent()` is a public factory that skips level checks. It may appear only in the web POST actions (asserted by the architecture test).
- `UnknownAction` and `ActionForbidden` extend `RuntimeException`; the web POST actions catch `InvalidArgumentException`. A web request with an unknown button must stay a 400, never a 500. Keep the ordered 41-name button whitelist so `grantMinutes` is not reachable from `/`.
- Time-dependent tests freeze the clock before services are first resolved (PHP-DI caches them). Many integration tests use `time()`; do not add new ones near midnight.
- Never run phpunit outside the gate. Subset: `cd server && GATE_SKIP_ASSETS=1 GATE_PHPUNIT_ARGS="--filter=/A|B/" bash scripts/test-gate.sh` (no spaces or `*`; check the test count in the output). Subset mode skips PHPStan: run it separately, and the full gate once per part.
- Every commit ends with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus

- Unknown or forged button on `POST /` and `POST /alerts`: 400 as today, not 500; a button of an action the catalogue has but the page does not list is refused.
- The audit entry of a web POST still names the session parent and no token.
- `/patterns/check` with an empty pattern still answers 204 on the page; the export with garbage `days` still behaves as today (page behaviour is kept, differences are documented, not silently unified).
- A page that moves shows the same text, order and links for the same data (characterization tests committed before the move).
- Architecture test cannot pass vacuously (self-test fixture) and fails with the class and the forbidden dependency named.

## Part A: decided fixes

Each task: failing test first, then the change; details and evidence in the decisions document.

### Task 1 (A1): Block now "Forever" also zeroes today
- [ ] Test (grant 15 minutes, then forever; today is 0 and `minutes_day` is `'0'`); `quickBlock` `forever` branch in `bootstrap/setups/services.php` also sets today's minutes to 0; fix the tooltip (`es.php`) and `docs/api/parent-v1.md`; CHANGELOG. Commit `fix: Block now forever also blocks today`.

### Task 2 (A2): Upper bounds for token settings
- [ ] `TokenSettings` maximums: `sample_interval_seconds` 300, `warn_seconds` 3600, `grace_period_seconds` 3600, `kill_after_seconds` 600, `offline_grace_period_seconds` 3600, `unassigned_daily_minutes` 1440, `minutes_day` 1440 (400 above); tests at each limit and limit+1; document in `parent-v1.md`. The console form is unchanged.

### Task 3 (A3): Child names: duplicate race and byte length
- [ ] `UserManagementService`: validate `strlen($name) <= 32` (fix the message and the collation comment); catch `PDOException` with `errorInfo[1] === 1062` around the write in `addUser` and `renameUser` and rethrow `InvalidArgumentException('That child already exists.')`. First read `PdoTransactionManager` to confirm it rethrows the original exception. Tests: 16 × "é" passes, 17 × "é" and 9 emoji fail; a fake repository throwing 1062 gives the duplicate message, another error propagates.

### Task 4 (A4): JSON 500 for the Parent API
- [ ] `HttpExceptionMiddleware` gets a logger; for `/api/parent/` paths only it catches `\Throwable`, logs it, and answers `ApiError::response(500, 'internal_error', <fixed message>)` with `no-store` and no exception text. Other paths rethrow. Extend `HttpExceptionMiddlewareTest` (JSON shape, no message leak, headers, non-API rethrow); add `internal_error` to the `parent-v1.md` errors table.

### Task 5 (A5): Leftovers
- [ ] `AdminServiceIntegrationTest::testTheTotalCanBeSwitchedOff...`: assert the two mappings exist before `removeMapping` (verify the default setup creates them).
- [ ] `.github/dependabot.yml`: weekly; github-actions, docker (`/mcp`, `/server`), composer, npm, pip; minor and patch grouped. Drop the pip entry if it cannot read `mcp/constraints.txt`.

## Part B: the guard and the writes

### Task 6 (B1): Architecture test with today's baseline (first, so it stops drift)
- [ ] `server/tests/Unit/ActionDependenciesTest.php`, no database and no container. Scan `src/Application/Action/*.php` (and `AlertBanner`) with `token_get_all` for `use` statements and inline names, plus constructor-type reflection for same-namespace classes (`GetChildAction` uses `GetIndex`). Forbidden: `Domain\Repository`, `Application\Query`, `Application\Report`, `Application\Service`, `CommandBus`, `FormCommandFactory`, persistence and audit classes, `Api\Read`. A `BASELINE` map (class to its remaining forbidden dependencies) equals today's state. Three tests: no dependency outside the baseline (message names class and dependency); no stale baseline entry ("remove X from BASELINE"); every Action file is in scope or in `EXEMPT` with a reason. A fixture self-test proves the scanner flags a forbidden `use`. Also assert `Caller::parent(` appears only in the web POST actions, and `Api\Read` is used only inside `Api/`.
- [ ] Gate subset plus PHPStan. Commit `test: architecture test for page dependencies`.

### Task 7 (B2): Web POSTs call `perform(Caller::parent(), ...)`
- [ ] Characterization tests first (green on old code): unknown button gives 400; the audit row names the parent; every one of the 41 buttons still maps to the same command (`FormCommandFactoryTest` exists; add a page-level check per group).
- [ ] `PostIndex` and `PostAlertsAction` pre-check the button against the ordered whitelist, then call `perform(Caller::parent(), $name, $input)`; map `UnknownAction` and `ActionForbidden` to the same 400 as an unknown button; drop their `CommandBus` and `FormCommandFactory` imports (the factory stays as the ordered button list); remove their `BASELINE` lines; `AdminViewTest` constructor edits only. `ContainerWiringTest` and the full gate green.

### Task 8 (B3): Parity tests and the three re-derivations
- [ ] `PageApiParityTest` (extends `ParentApiTestCase`, session parent, one rich fixture): compares page builder and API reader on shared facts for the pages that already share a builder (`/alerts`, `/report`, `/charts`, `/suggestions`; `/` and `/children/{id}` get their rows in C4/C5). Characterization tests for the weak pages first: `/report`, `/charts`, `/alerts` (labels, 15/30/60 buttons, 20 vs 200), `/children/{id}` (web 404 "No such child."), the `/` blocks (Needs attention, Get started, Right now, Recent), `/patterns/check` empty, export `days` garbage.
- [ ] Extract one place for: the alert caps (20 and 200 today in three places), the child lookup, and the own/counted limit logic (`ActivitiesReader` and `AdminViewService`). Existing behaviour unchanged.

## Part C: reads move onto the readers (page by page; gated as above)

For every task: characterization commit (green on the old code), then parity row, then the move commit that removes the page's `BASELINE` lines. API additions only as raw facts (below).

### Task 9 (C1): `/suggestions`, `/patterns/preview`, `/patterns/check`, `/export/activity.csv`
- [ ] Pages call the matching `ParentApi` method; keep each page's own status and parsing where it differs from the API (204 on empty check; `(int) days`), documented in a comment and pinned by the characterization tests.

### Task 10 (C2): `/alerts`, `/alerts/live`, `AlertBanner`
- [ ] Reader supplies the alerts and rules; the translated type label is made in the page layer. `AlertBanner` memoizes (it calls `alerts()` twice per page today) and keeps its `Throwable` guard; it reads through the reader, not `perform`/HTTP.

### Task 11 (C3): `/charts`, `/report`
- [ ] Chart geometry moves from the template into one pure presenter fed by the trends reader data (only the geometry assertions of `ActivityTrendServiceTest` move to a presenter test). `/report` keeps the shared `report-body.twig` and the weekly email on `WeeklyReportQuery`; the page maps API keys to what the partial reads, or the partial is split; decide when reading the code and note the choice in the ledger.

### Task 12 (C4): `/children/{id}` (decision-gated)
- [ ] Child page stops calling `GetIndex::variables()` (loads the whole console); uses the child reader plus the limit and setting views it needs. API gains `is_total` on limits outside the child endpoint if the page needs it. Settings shape: the page needs keyed limit settings that `SettingsData` flattens; add a page-side adapter rather than changing the API contract.

### Task 13 (C5a): `/` audit tab, then devices tab
- [ ] One tab at a time as the generic recipe says. The audit tab and the devices tab (with `unassigned_accounts` and `client_package`) read through the API readers; page formatting stays page-side. Before moving, check the page shows nothing the reader lacks (devices: update state, last-seen text); add raw fields to the API only if an MCP client would want them.

### Task 14 (C5b): `/` settings tab
- [ ] The settings tab (global settings, access rules, retention, client settings) reads through the settings reader. Keyed settings that `SettingsData` flattens are re-keyed by a page-side adapter; the API contract does not change.

### Task 15 (C5c): `/` feed tab
- [ ] The recent-activity feed (recent, unclassified, sites) reads through the activity reader; "Recent titles" and unclassified blocks pinned first by characterization tests.

### Task 16 (C5d): `/` activities tab
- [ ] API change, raw facts only: `activities[].limits` lists every limit of every child with `counted: bool` (first check that `mcp/` only passes the data through and nothing relies on the old "counted limits only" meaning; update `docs/api/parent-v1.md`, `openapi.yaml`, fixtures and `ParentApiDocsTest`). The activities tab (switch per limit, own-limit rule via the single shared helper from Task 8) reads through `ActivitiesReader`.

### Task 17 (C5e): `/` overview and setup wizard
- [ ] API gains setup progress (raw facts the "Get started" wizard needs; documented). Move the "Needs attention" block (`index.twig:75-104`, a duplicate of `OverviewReader::attention`) and the "Total limit always on" rule (`index.twig:471-476`) into PHP so Twig only renders. The overview reads through `OverviewReader`. Measure `getView` called twice per load (`OverviewReader.php:265`, `ActivityReader.php:20`) before adding a memo; add one only if the measurement justifies it.

### Task 18 (C5f): cleanup
- [ ] Delete `AdminViewService` and `GetIndex::variables()` when nothing uses them; empty `BASELINE` (only the permanent `EXEMPT` list remains); update the design doc's delivery list and the CHANGELOG; run the full gate, PHPStan and the front-end tests once.

## Definition of done per task

Characterization commit before the move commit; parity row added; `BASELINE` lines removed with the move; `git diff` of `server/tests` is additions only (plus the allowed `AdminViewTest` constructor edits); subset gate green, PHPStan green; full gate once per part; CHANGELOG line when behaviour changes (Part A).
