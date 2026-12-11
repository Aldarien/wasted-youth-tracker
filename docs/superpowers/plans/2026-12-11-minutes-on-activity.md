# Minutes on an Activity Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A parent sets a child's daily minutes for an activity on the activity's card.

**Architecture:** No new kind of limit. `ActivityLimit` decides which ordinary limit is an activity's own; one command creates, updates or removes it. A rename event keeps the names in step.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI, Twig, MySQL.

**Spec:** [docs/superpowers/specs/2026-12-11-minutes-on-activity-design.md](../specs/2026-12-11-minutes-on-activity-design.md)

## Global Constraints

- Branch `feature/activity-minutes`; all paths below are under `server/` unless they start with `docs/` or `CHANGELOG.md`.
- Strict TDD. Tests only through the gate: `cd server && GATE_SKIP_ASSETS=1 GATE_PHPUNIT_ARGS="--filter=/NAME/" bash scripts/test-gate.sh`.
- PHPStan: `cd server && MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -w /app wytgate-php:local vendor/bin/phpstan analyse --no-progress`.
- No change to time calculation or to the Windows client.
- Names match exactly (`===`), using the activity name as read back from the database.
- Every new UI text goes through `t()` and has a Spanish entry in `src/Infrastructure/I18n/lang/es.php`.
- If CSS or JS sources change, rebuild assets in a `node:22` container and commit `public/assets`.
- Commits end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`. No push.

## Review Focus

- Saving an untouched, empty box on an own limit that has no daily minutes (it blocks the activity) must not remove it. Task 1.
- An activity name with accents or other non-ASCII characters must find its own limit again after saving. Task 1.
- Two children with a limit of the same name: saving one child's box must not touch the other's. Task 1.
- Renaming an activity to the Total limit's name must not produce a second limit called Total. Task 3.
- A hand-made POST naming Everything else, an unknown child or a negative number is refused with nothing changed. Task 1.

---

### Task 1: Set an activity's minutes

**Files:**
- Create: `src/Application/Service/ActivityLimit.php`, `src/Application/Service/ActivityMinutesService.php`, `src/Application/Command/SetActivityMinutesCommand.php`
- Modify: `src/Application/Command/FormCommandFactory.php`, `bootstrap/setups/services.php`
- Test: `tests/Unit/ActivityLimitTest.php`, `tests/Integration/ActivityMinutesTest.php` (extends `WebTestCase`, posts to `/` as `ActivitiesUiTest` does)

**Interfaces:**
- `$userLimits` below is one child's entry of `ConfigRepositoryInterface::findAllLimitConfigsForUsers()`: `array<int, array<string, mixed>>`, limit id => `name`, `is_total`, config keys.
- Produces `ActivityLimit::own(string $activityName, array $userLimits, int[] $countedLimitIds): ?int` — the lowest id that is not the Total, has that name and is counted.
- Produces `ActivityLimit::named(string $activityName, array $userLimits): ?int` — the same without the "counted" condition.
- Produces `ActivityMinutesService::set(string $userId, int $classId, ?int $minutes): void`, running in one `TransactionManagerInterface::run`.
- Produces `SetActivityMinutesCommand(string $userId, int $classId, ?Minutes $minutes)`; form fields `setActivityMinutes`, `userId`, `classId`, `minutes` (read with `optionalInt`).

- [ ] **Step 1: Failing unit tests** for `own` and `named`: the Total with the same name is skipped; an uncounted limit is found by `named` only; of two counted matches the lower id wins; a name differing in case does not match; no match is `null`.
- [ ] **Step 2: Failing integration tests**, one per behavior:
  - `testANumberCreatesTheOwnLimit`: after posting 60 for kevin and Games there is a limit `Games` with `minutes_day` `60`, Games counts against it and still counts against the Total.
  - `testANumberUpdatesTheOwnLimit`: posting 30 then 0 leaves one limit `Games`, `minutes_day` `0`.
  - `testANumberAdoptsALimitWithTheActivityName`: an existing uncounted limit `Games` gets the mapping and the minutes; no second limit.
  - `testEmptyWithoutAnOwnLimitChangesNothing`.
  - `testEmptyRemovesAnOwnLimitThatHasOnlyDailyMinutes`.
  - `testEmptyIsRefusedWhenTheLimitCountsAnotherActivity` and `...HasOtherSettings` (a `times` value): status 400, body contains `edit it on the child's page`, limit and config unchanged.
  - `testEmptyLeavesALimitWithoutDailyMinutes`: own limit with no `minutes_day` stays, status 303.
  - `testRefusals`: classId 1; classId of an activity named like the Total; unknown userId; unknown classId; minutes `-5`. Each 400, limit count unchanged.
  - `testOnlyThatChildChanges`: two children with a limit `Games`.
  - `testANonAsciiName`: activity `Música`, post 20 then 25, one limit, value `25`.
  - `testItIsAudited`: the audit log has action `SetActivityMinutes` whose detail contains the minutes.
- [ ] **Step 3:** Run `--filter=/ActivityLimit|ActivityMinutes/`. Expected: FAIL (classes missing).
- [ ] **Step 4: Implement** the signatures above. Refusals are `InvalidArgumentException` (`PostIndex` turns it into a 400 with the message). "Other settings" means any key besides `name`, `is_total`, `minutes_day`; "counts another activity" means any other class id maps to the limit. Creating, mapping and setting go through `LimitManagementServiceInterface` and `MappingManagementServiceInterface`. Register the command on the bus.
- [ ] **Step 5:** Run `--filter=/ActivityLimit|ActivityMinutes|ContainerWiring|Audit/` and PHPStan. Expected: PASS.
- [ ] **Step 6:** Commit `feat(server): set an activity's daily minutes for a child`.

### Task 2: The box on the activity card

**Files:**
- Modify: `src/Application/Service/AdminViewService.php`, `src/Application/ViewModel/AdminPageView.php`, `resources/views/index.twig` (inside the `article.app-group-card`, above `.counts-against`), `src/Infrastructure/I18n/lang/es.php`
- Test: `tests/Integration/ActivityMinutesTest.php`

**Interfaces:**
- Consumes `ActivityLimit::own`, the form fields of Task 1.
- Produces view variable `activityMinutes[classId][userId]`: the own limit's `minutes_day` as a string, or `null`.

- [ ] **Step 1: Failing tests** on `GET /`: each activity card except Everything else has, per child, a form with `name="setActivityMinutes"` and an `input type="number" name="minutes" min="0"` with an accessible label naming child and activity; the value is empty before saving and `60` after saving 60; Everything else has none; the page in Spanish has no English text from this section.
- [ ] **Step 2:** Run `--filter=/ActivityMinutes/`. Expected: FAIL.
- [ ] **Step 3: Implement.** Section title `Daily minutes`, tip: `Saving a number gives this child a time limit named after the activity. Saving an empty box removes that limit. Time here still counts against the Total limit.` One plain `<form method="post">` per child with `csrf_field()`, works without script, Save is an icon button like the others on the page.
- [ ] **Step 4:** Run `--filter=/ActivityMinutes|Ui|AdminView|Translation/` and PHPStan. Expected: PASS.
- [ ] **Step 5:** Commit `feat(server): daily minutes per child on each activity`.

### Task 3: Renaming an activity renames its own limits

**Files:**
- Create: `src/Domain/Event/ClassRenamed.php`, `src/Application/Event/RenameActivityLimits.php`
- Modify: `src/Application/Service/ClassManagementService.php` (`renameClass`), `bootstrap/setups/services.php` (event dispatcher factory)
- Test: `tests/Integration/ActivityMinutesTest.php`

**Interfaces:**
- Consumes `ActivityLimit::own`.
- Produces `ClassRenamed(int $classId, string $oldName, string $newName)`, dispatched inside a transaction; names as stored before and after.

- [ ] **Step 1: Failing tests:** renaming Games to Juegos renames each child's own limit and the box still shows its minutes; a limit named Games that does not count the activity keeps its name; the Total keeps its name; renaming an activity to `Total` leaves the own limit as `Games`.
- [ ] **Step 2:** Run `--filter=/ActivityMinutes/`. Expected: FAIL.
- [ ] **Step 3: Implement.** The listener skips a child whose Total limit has the new name.
- [ ] **Step 4:** Run `--filter=/ActivityMinutes|ActivitiesUi|Classification|AdminService|ContainerWiring/` and PHPStan. Expected: PASS.
- [ ] **Step 5:** Commit `feat(server): an activity's limits follow its new name`.

### Task 4: Parent API and documentation

**Files:**
- Modify: `src/Application/Api/Read/ActivitiesReader.php`, `docs/api/parent-v1.md`, `CHANGELOG.md`
- Test: `tests/Integration/ParentApiListsTest.php`

**Interfaces:**
- Consumes `ActivityLimit::own`.
- Produces in each `activities[].limits[]` entry: `minutes_day` (`int|null`) and `own` (`bool`).

- [ ] **Step 1: Failing test:** after saving 60 for kevin and Games, `/api/parent/v1/activities` shows that entry with `minutes_day` `60` and `own` true, and the Total entry with `own` false.
- [ ] **Step 2:** Run `--filter=/ParentApi/`. Expected: FAIL.
- [ ] **Step 3: Implement**, update the activities section of the API document, add under Unreleased > Added: `Daily minutes per child on each activity card.`
- [ ] **Step 4:** Run `--filter=/ParentApi/` and PHPStan. Expected: PASS.
- [ ] **Step 5:** Commit `feat(server): the activities read shows each limit's daily minutes`.
