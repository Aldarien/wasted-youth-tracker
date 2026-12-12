# Parent API step 3: actions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A token can run every parent write the console can run, within its level, through `POST /api/parent/v1/actions/{name}`; the new `grantMinutes` gives "N more minutes now".

**Architecture:** One `ActionCatalogue` of `ActionDefinition`s (name, fields, level, builder of a `Command`) replaces the body parsing in `FormCommandFactory`, which becomes a thin adapter over it. `ParentApi::perform(caller, name, input)` checks the caller's level, parses the input, dispatches the command on the existing audited `CommandBus`. The HTTP controller only turns JSON into `perform` and exceptions into `ApiError`. "N more minutes" moves out of `TimeRequestService` into a service that approval and `grantMinutes` share.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI, MySQL, PHPUnit, PHPStan.

**Spec:** `docs/superpowers/specs/2026-12-10-parent-api-and-mcp-design.md` (Actions, HTTP API, What a token may do, Delivery order item 3).

## Global Constraints

- Routes live in the existing `/api/parent/v1` group (token only, `AUTH_MODE=session` only): `POST /actions/{name}` with a JSON object, `GET /actions` listing what the token may run with each action's fields. Success is `200 {"status":"done"}`. Errors use `ApiError::response`: 400 `invalid_request`, 403 `forbidden` (level too low or never by token), 404 `not_found` (unknown action, or a limit that is not the child's: `LimitNotOwnedByUserException`). Any other `InvalidArgumentException` or `Domain\Exception\DomainException` is 400. Anything else stays a 500.
- Action names are the console's button names (`quickBlock`, `addAccessRule`, ...). Field names are the console form field names, unchanged (for example `overrideDate`, `selectedUser`).
- Input accepts JSON ints for int fields and numeric strings (as forms send them); JSON floats and bools in an int slot are rejected; every string is trimmed; `bool` fields exist only in the catalogue (`saveAlertRules.limitReached`), the web adapter turns checkbox presence into `true`/`false` before calling the catalogue.
- Levels (a token includes the levels below it; the signed-in parent runs everything):
  - **daily**: `grantMinutes`, `quickBlock` with duration `now` or `today`, `unlockOverride` and `clearOverrides` when `overrideDate` is today (server date from `Clock`), `approveTimeRequest`, `acknowledgeAlert`, `acknowledgeAllAlerts`, `dismissClientError`.
  - **manage**: `setOverrideMinutes`, `setOverrideSlots`, `unlockOverride` and `clearOverrides` for any date, `quickBlock` with `forever`, `addUser`, `renameUser`, `addLimit`, `renameLimit`, `removeLimit`, `setLimitConfig`, `clearLimitConfig`, `setActivityMinutes`, `addClass`, `renameClass`, `removeClass`, `addClassification`, `changeClassification`, `removeClassification`, `addSiteRule`, `addMapping`, `removeMapping`, `reclassify`, `addRuleFromTitle`, `addRuleFromSuggestion`, `blockTitle`, `addAccessRule`, `removeAccessRule`, `setUserConfig`, `clearUserConfig`, `setGlobalConfig`, `clearGlobalConfig`, `saveAlertRules`, `approveUpdate`.
  - **never by token** (catalogue level `null`): `removeUser`, `revokeDevice`, `assignAccount`, `untrackAccount`, `unassignAccount`, `setRetention`, `prune`. Device creation, uninstall codes and token management are not in the catalogue (their web actions keep their own parsing until step 5).
- `quickBlock.duration` must be `now`, `today` or `forever`; anything else is 400 (the form only ever sends those three; `now` and `today` do the same).
- Token setting keys (`setUserConfig`, `clearUserConfig`, `setGlobalConfig`, `clearGlobalConfig`, `setLimitConfig`, `clearLimitConfig`): only the keys the console forms offer, validated. Per child and global: `sample_interval_seconds` (int ≥ 5), `warn_seconds`, `grace_period_seconds`, `kill_after_seconds`, `offline_grace_period_seconds` (int ≥ 0), `only_allowed_sites`, `only_allowed_apps` (`true`), `time_up_action` (`none|lock|logoff`), `return_action` (`none|lock|logoff|shutdown`); global only: `unassigned_daily_minutes` (int ≥ 0); limit: `minutes_day` (int ≥ 0) and `times` (parsed as slots). Never `retention.*`. The signed-in parent keeps today's behaviour (any key).
- `grantMinutes` (`userId`, `limitId`, `minutes`): today only; `minutes` 1 to 240; any limit of that child; opens a window from now when the limit has time windows; unlocks the limit for today; refused (400) for a limit with no daily minutes. `approveTimeRequest` gets the same rules by sharing the code (it now also unlocks, and refuses a limit with no daily minutes).
- Every change goes through the `CommandBus`, so `AuditingCommandBus` records it with the token (already built). A new command needs a handler in `bootstrap/setups/services.php`.
- The web console looks and behaves as before; existing UI and unit tests pass unchanged except where a task says so.
- JSON responses as in step 2: `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`.
- Strict TDD: test, see it fail, implement, see it pass, commit. Tests only through `server/scripts/test-gate.sh`. Subset: `cd server && GATE_SKIP_ASSETS=1 GATE_PHPUNIT_ARGS="--filter=/NameA|NameB/" bash scripts/test-gate.sh` (no inner quotes; logs to the scratchpad). PHPStan alone: `cd server && MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -w /app wytgate-php:local vendor/bin/phpstan analyse --no-progress`, expected `[OK] No errors`, before every commit.
- Commits end with the attribution line given to the executing session.

## Review Focus

1. A JSON float, bool, array or null where an int or string is expected must give 400, never a 500 or a silently cast value.
2. A `daily` token sending `unlockOverride`/`clearOverrides` with yesterday's or tomorrow's date, or an impossible date (`2026-02-31`), must get 403 or 400, never run.
3. A `manage` token setting `retention.days` or any key outside the allowlist through `setGlobalConfig`, `setUserConfig` or `setLimitConfig` must get 403/400 and change nothing.
4. `grantMinutes` for another child's limit id must be 404; 0, 241 and `-5` minutes must be 400; a limit with no daily minutes must be 400 and leave overrides untouched.
5. Every command class dispatched by the catalogue has a registered handler (no "No handler registered" at run time), and every catalogue entry has a level or an explicit `null`.

## File structure

| Path (under `server/`) | Responsibility |
|---|---|
| `src/Application/Api/Action/ActionDefinition.php` | Name, fields, minimum level, optional date-dependent level, builder |
| `src/Application/Api/Action/Field.php`, `FieldType.php` | Field metadata and typed parsing (`string`, `int`, `optionalInt`, `date`, `bool`) |
| `src/Application/Api/Action/ActionCatalogue.php` | All definitions, lookup, `names()`, listing for a caller |
| `src/Application/Api/Action/Caller.php` | `Caller::parent()` (signed-in) or `Caller::token(TokenLevel)`; `may(ActionDefinition, array $input)` |
| `src/Application/Api/Action/TokenSettings.php` | Allowlist and value validation for token setting actions |
| `src/Application/Api/Action/{UnknownAction,ActionForbidden}.php` | Exceptions mapped to 404 and 403 |
| `src/Application/Service/MinutesGrantService.php` | "N more minutes today" shared by approval and `grantMinutes` |
| `src/Application/Command/GrantMinutesCommand.php` | `userId`, `limitId`, `Minutes`-like int minutes |
| `src/Application/Command/FormCommandFactory.php` | Thin adapter: finds the button name, calls the catalogue |
| `src/Application/Action/Api/{PostActionAction,GetActionsAction}.php` | The two routes |
| `tests/Integration/ParentApiTestCase.php` | Gains `apiPost` |

---

### Task 1: Catalogue core, `perform` and the first actions

**Files:**
- Create: `src/Application/Api/Action/{ActionDefinition,Field,FieldType,ActionCatalogue,Caller,UnknownAction,ActionForbidden}.php`
- Modify: `src/Application/Api/ParentApi.php`, `src/Application/Api/LocalParentApi.php`, `bootstrap/setups/services.php` (catalogue and `LocalParentApi` wiring)
- Test: `tests/Unit/ActionCatalogueTest.php`, `tests/Integration/ParentApiPerformTest.php`

**Interfaces:**
- Produces: `ParentApi::perform(Caller $caller, string $action, array $input): void` (throws `UnknownAction`, `ActionForbidden`, `\InvalidArgumentException`); `ParentApi::actions(Caller $caller): array` returning `[{name, level (string|null), fields: [{name, type, required}]}]` for what the caller may run; `ActionCatalogue::find(string $name): ?ActionDefinition`, `::all(): array<string, ActionDefinition>`; `ActionDefinition::__construct(string $name, ?TokenLevel $level, array $fields, \Closure $build, ?\Closure $levelFor = null)` where `$build(array $input): Command` receives parsed input and `$levelFor(array $input, DateTimeImmutable $now): ?TokenLevel` overrides `$level` from the input; `Caller::mayRun(ActionDefinition, array $parsedInput, DateTimeImmutable $now): bool`.
- Consumes: `TokenLevel::allows`, `CommandBus`, `Clock`.

- [ ] **Step 1: Tests (unit).** `ActionCatalogueTest`: `testEveryActionDeclaresALevelOrNever` (iterate `all()`; each definition has a `TokenLevel` or `null` set deliberately — the constructor has no default for `$level`), `testIntFieldsAcceptIntsAndNumericStringsOnly` (`7`, `'7'` ok; `7.0`, `true`, `[]`, `null`, `''` rejected with `InvalidArgumentException` naming the field), `testStringFieldsAreTrimmedAndMustBeStrings`, `testDateFieldRejectsImpossibleDates` (`2026-02-31` rejected), `testUnknownFieldsAreIgnored`, `testCallerLevels` (parent runs a `null`-level action; `Caller::token(Daily)` cannot run a `Manage` one; `Read` runs nothing).
- [ ] **Step 2: Run, see it fail.**
- [ ] **Step 3: Implement** the classes in the file table. `FieldType::parse(string $field, mixed $value): mixed` holds the parsing moved from `FormCommandFactory` (`requiredString`, `requiredInt`, `optionalInt`, `requiredDate` — with a real calendar check, comparing the formatted date back to the input). Register the first entries `dismissClientError` (daily), `acknowledgeAlert` (daily; `alertId` int), `acknowledgeAllAlerts` (daily; no fields), `approveTimeRequest` (daily; `alertId`, `minutes` ints). `LocalParentApi::perform` order: `find` (else `UnknownAction`) → parse input → `Caller::mayRun` (else `ActionForbidden`) → `CommandBus::dispatch`. Parsing precedes the level check only for the fields `levelFor` needs.
- [ ] **Step 4: Integration test** `ParentApiPerformTest` (through `LocalParentApi` from the container): a `daily` caller dismisses a client error and acknowledges an alert (audit row exists with the token id); a `read` caller gets `ActionForbidden`; an unknown name gets `UnknownAction`; `actions($read)` is `[]`, `actions($daily)` lists the four with their fields.
- [ ] **Step 5: Gate subset** `/ActionCatalogue|ParentApiPerform|ContainerWiring/` plus PHPStan; commit.

### Task 2: Move the children, limits, overrides, settings and alert actions into the catalogue

**Files:**
- Modify: `src/Application/Api/Action/ActionCatalogue.php`, `src/Application/Command/FormCommandFactory.php`, `src/Application/Action/PostAlertsAction.php`, `bootstrap/setups/services.php`
- Test: `tests/Unit/FormCommandFactoryTest.php` (new), existing `AdminViewTest`, `RetentionServiceTest`, `RuleSuggestionServiceTest`, UI tests unchanged

**Interfaces:**
- Consumes: Task 1. Produces: catalogue entries for `addUser`, `renameUser`, `removeUser` (null), `dismissClientError`, `addLimit`, `renameLimit`, `removeLimit`, `setLimitConfig`, `clearLimitConfig`, `setOverrideMinutes`, `setOverrideSlots`, `unlockOverride`, `clearOverrides`, `quickBlock`, `setUserConfig`, `clearUserConfig`, `setGlobalConfig`, `clearGlobalConfig`, `saveAlertRules`, `acknowledgeAllAlerts`; `FormCommandFactory::create(array $body): Command` unchanged signature.
- `unlockOverride`/`clearOverrides` use `levelFor`: `Daily` when `overrideDate` equals `$now->format('Y-m-d')`, else `Manage`. `quickBlock` uses `levelFor`: `Manage` for `forever`, else `Daily`. `overrideDate` is validated as a real date (today the factory does not check it).

- [ ] **Step 1: Characterization first.** `FormCommandFactoryTest`: for each action above, a form body → the exact command (class and fields) the factory builds today (write against the current factory and run it GREEN before touching it); plus failing cases: missing field message `Missing form field: <name>`, `quickBlock` with duration `sometimes` now rejected, `saveAlertRules` with `limitReached` absent/present.
- [ ] **Step 2: Add the entries** to the catalogue, with a JSON test per level rule (`daily` runs `quickBlock` `today`, is forbidden `forever`; `daily` runs `unlockOverride` for today, forbidden for yesterday; impossible date → `InvalidArgumentException`).
- [ ] **Step 3: Rewrite `FormCommandFactory::create`** to look for the first catalogue name present as a key of `$body` (same precedence as today: the factory's current `if` order is the catalogue's registration order for the actions moved so far) and build through the catalogue. `PostAlertsAction` calls the catalogue for `acknowledgeAlert`, `acknowledgeAllAlerts`, `approveTimeRequest`, `saveAlertRules` (checkbox → bool there).
- [ ] **Step 4: Remove the moved branches and helpers** from `FormCommandFactory` (the parsing helpers now live in `FieldType`). Characterization and existing tests stay green.
- [ ] **Step 5: Gate subset** `/FormCommandFactory|ActionCatalogue|AdminView|Retention|RuleSuggestion|Alert|Ui/` plus PHPStan; commit.

### Task 3: Move the activities, classification, patterns, mappings, access rules, retention, devices and prune actions

**Files:**
- Modify: `src/Application/Api/Action/ActionCatalogue.php`, `src/Application/Command/FormCommandFactory.php`, `bootstrap/setups/services.php` (Clock for `addAccessRule`)
- Test: `tests/Unit/FormCommandFactoryTest.php`, `tests/Unit/ActionCatalogueTest.php`

**Interfaces:**
- Produces entries for the remaining `FormCommandFactory` actions: `addClass`, `renameClass`, `removeClass`, `reclassify`, `addClassification`, `addSiteRule`, `changeClassification`, `removeClassification`, `setActivityMinutes`, `addMapping`, `removeMapping`, `addRuleFromTitle`, `addRuleFromSuggestion`, `blockTitle`, `approveUpdate`, `revokeDevice` (null), `assignAccount` (null), `untrackAccount` (null), `unassignAccount` (null), `setRetention` (null), `prune` (null), `addAccessRule`, `removeAccessRule`. Levels per Global Constraints.
- `addAccessRule`: an `except` rule's `until` is `Clock` now + minutes (today `time()`); minutes 1..1440 as today (`AccessRule::MAX_EXCEPTION_MINUTES`); blank `accessScope` means everyone.
- `addRuleFromTitle.className` is wrapped in `ClassName` like `addRuleFromSuggestion` (today it is a raw string; the service rejects empty already, so no behaviour change).

- [ ] **Step 1: Characterization tests first** for each action (as Task 2 step 1), including `addAccessRule` `except` with a `FrozenClock` once the clock is injected (red for the deterministic `until`).
- [ ] **Step 2: Add the entries and delete the factory's remaining branches**; `FormCommandFactory::create` becomes only name lookup + catalogue call (≈20 lines).
- [ ] **Step 3: Coverage test** `testEveryCommandOfTheFactoryHasACatalogueEntry`: every action named in Global Constraints (all three levels) equal `array_keys(ActionCatalogue::all())` plus `grantMinutes` after Task 5 (assert the exact set with the known-extras list in the test).
- [ ] **Step 4: Handler coverage test** `testEveryCatalogueCommandHasAHandler`: build each entry's command from a sample input and assert `CommandBus` has a handler registered for its class (use the container's bus with a no-op registration check, not a dispatch).
- [ ] **Step 5: Gate subset** `/FormCommandFactory|ActionCatalogue|AccessRulesUi|Ui|Retention|ContainerWiring/` plus PHPStan; commit.

### Task 4: Token setting keys

**Files:**
- Create: `src/Application/Api/Action/TokenSettings.php`
- Modify: `src/Application/Api/Action/ActionCatalogue.php`, `src/Application/Api/LocalParentApi.php`
- Test: `tests/Unit/TokenSettingsTest.php`, `tests/Integration/ParentApiPerformTest.php`

**Interfaces:**
- Produces: `TokenSettings::check(string $scope, string $key, ?string $value): void` where `$scope` is `user`, `global` or `limit`; throws `ActionForbidden` for a key outside the allowlist (including every `retention.*`, case-insensitively, and the access-rule key shape `^(block|allow|except)_(site|app)_`), `\InvalidArgumentException` for a bad value; `$value` is `null` for the clear actions. `LocalParentApi::perform` calls it when the caller is a token and the action is one of the six setting actions.

- [ ] **Step 1: Unit tests** for every key in Global Constraints: valid values pass, `warn_seconds=-1`, `sample_interval_seconds=4`, `time_up_action=reboot`, `only_allowed_sites=false` fail; `retention.days`, `Retention.Days`, `retention.last_run_at`, `theme`, `block_site_deadbeef`, `unassigned_daily_minutes` at user scope are forbidden; `times` is parsed with `SlotParser` and a bad expression is a 400.
- [ ] **Step 2: Implement `TokenSettings`**; wire into `perform` for tokens only (the signed-in caller keeps accepting any key).
- [ ] **Step 3: Integration:** a `manage` token sets `warn_seconds` globally and for a child (value stored), is forbidden for `retention.days` (stored value unchanged); the signed-in caller can still set `theme`.
- [ ] **Step 4: Gate subset** `/TokenSettings|ParentApiPerform/` plus PHPStan; commit.

### Task 5: `grantMinutes` and shared approval

**Files:**
- Create: `src/Application/Service/MinutesGrantService.php`, `src/Application/Command/GrantMinutesCommand.php`
- Modify: `src/Application/Service/TimeRequestService.php` (approval delegates), `src/Application/Api/Action/ActionCatalogue.php`, `src/Application/Audit/CommandAuditFormatter.php`, `bootstrap/setups/services.php` (handler, wiring)
- Test: `tests/Integration/GrantMinutesTest.php`, existing `tests/Integration/TimeRequestTest.php`

**Interfaces:**
- Produces: `MinutesGrantService::grant(string $userId, int $limitId, int $minutes): void` — moves the arithmetic of `TimeRequestService::approve` (had seconds = `max(allowance, spent)` rounded up to whole minutes, plus `$minutes`, set as today's override via `OverrideManagementService::setMinutes`; `SlotParser::withWindowFromNow` when the limit has time windows) and adds `OverrideManagementService::unlock` for today and the refusal `InvalidArgumentException('That limit has no daily minutes, so more minutes would restrict it. Set its daily minutes first.')` when the allowance is null; minutes outside 1..`TimeRequestService::MAX_MINUTES` → `InvalidArgumentException('Give between 1 and 240 minutes.')`. `GrantMinutesCommand(string $userId, int $limitId, int $minutes)`. Catalogue entry `grantMinutes` (daily; `userId` string, `limitId` int, `minutes` int).
- `TimeRequestService::approve` keeps its signature and its alert checks and delegates the grant to `MinutesGrantService`, then acknowledges the alert.
- Audit line for `GrantMinutesCommand` names child, limit and minutes (follow the override commands in `CommandAuditFormatter`).

- [ ] **Step 1: Failing tests** `GrantMinutesTest` (FrozenClock at noon; limit with 60 daily minutes, 20 spent): grant 30 → today's total 90 (`60`-minute allowance + 30); after the allowance was used up (spent 70) grant 10 → total 80 (minutes left, not "more than the limit"); limit with windows outside the hours gets a window from now for the minutes; a limit with `locked` and no unlock gets `unlocked` for today; a limit with no daily minutes → refused and no override row; `0`, `241`, `-5` refused; another child's limit → `LimitNotOwnedByUserException`; approval of a time request on a locked limit now unlocks it, and on a limit with no daily minutes is refused with the alert left open.
- [ ] **Step 2: Run `TimeRequestTest` first** (green) so the refactor has a net; then implement the service, move the code out of `approve`, add handler and audit text.
- [ ] **Step 3: Gate subset** `/GrantMinutes|TimeRequest|ActionCatalogue|CommandAudit|ContainerWiring/` plus PHPStan; commit.

### Task 6: HTTP routes, docs, spec text

**Files:**
- Create: `src/Application/Action/Api/{PostActionAction,GetActionsAction}.php`
- Modify: `bootstrap/routes.php`, `bootstrap/setups/services.php`, `src/Application/Action/Api/JsonResponse.php` (none if `ok()` suffices), `tests/Integration/ParentApiTestCase.php` (add `apiPost(App, string $path, string $secret, array $body)` sending `Content-Type: application/json`), `docs/api/parent-v1.md`, `docs/api/openapi.yaml`, `docs/superpowers/specs/2026-12-10-parent-api-and-mcp-design.md`, `CHANGELOG.md`
- Test: `tests/Integration/ParentApiActionsTest.php`

**Interfaces:**
- Consumes: `ParentApi::perform/actions`, `RequireParentToken::TOKEN_ATTRIBUTE` for the caller (`Caller::token($token->level)`), `ApiError::response`.

- [ ] **Step 1: Failing tests** `ParentApiActionsTest`: no token → 401; `read` token `POST /actions/dismissClientError` → 403 `forbidden`; `daily` token → 200 `{"status":"done"}` and an audit row naming the token; unknown action → 404; body that is not a JSON object (`[]`, `"x"`, invalid JSON, wrong content type) → 400; Review Focus items 1–4 end to end (`grantMinutes` with `"minutes": 1.5`, `true`, `null`; `daily` `unlockOverride` for yesterday → 403; `manage` `setGlobalConfig retention.days` → 403 and value unchanged; another child's limit → 404); `GET /actions` for `read` is `{"actions":[]}`, for `manage` lists `addLimit` with its fields and no `never` action; a response carries `Cache-Control: no-store`; in `proxy` mode the routes are 404.
- [ ] **Step 2: Implement** the two controllers, register `POST /actions/{name}` and `GET /actions` in the group, map exceptions as in Global Constraints.
- [ ] **Step 3: Docs.** `parent-v1.md`: the two routes, request/response shapes, error codes, the action table with levels and fields, setting keys for tokens, `grantMinutes` rules. `openapi.yaml`: both routes and the shared error schema (keep the file valid YAML; follow how step 2 documented the GETs). Spec: in "MCP server" replace the sentence that Allow today does not undo Block now (it now also removes a zero-minute block of the day; "undo today's changes" still also discards minutes and windows given today); add the removes, `acknowledgeAllAlerts`, `setActivityMinutes`, the setting-key allowlist and the `quickBlock` durations to the level table; record that approval and `grantMinutes` share rules. `CHANGELOG.md`: Added line for the actions API and `grantMinutes`; Changed line for approval (unlocks; refuses a limit with no daily minutes).
- [ ] **Step 4: Full subset** `/ParentApi|ActionCatalogue|FormCommandFactory|GrantMinutes|TimeRequest|TokenSettings|HttpErrorResponse|Ui/` plus PHPStan and the front-end tests; commit.
