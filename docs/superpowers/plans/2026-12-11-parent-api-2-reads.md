# Parent API step 2: reads Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An access token can read everything the web console shows, as JSON under `/api/parent/v1`.

**Architecture:** An application-level `ParentApi` interface with one thin implementation, `LocalParentApi`, that delegates to one small reader class per route. HTTP controllers only turn query parameters into arguments and arrays into JSON. Logic the web pages already hold in actions (device list, pattern preview, CSV export) moves into application services that both the page and the API use. Step 5 later moves the pages onto `ParentApi`.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI, MySQL, PHPUnit, PHPStan.

**Spec:** `docs/superpowers/specs/2026-12-10-parent-api-and-mcp-design.md` (HTTP API, Delivery order item 2).

## Global Constraints

- Every route is `GET`, under `/api/parent/v1`, inside the existing group in `server/bootstrap/routes.php` (token only, session mode only). Any token level, `read` included, may call all of them.
- No writes to the data, except the audit line of the CSV export.
- JSON keys are `snake_case`. Instants are Unix seconds (`int` or `null`), durations are seconds, calendar dates are `Y-m-d`, times of day are `HH:MM`. No translated or formatted phrases ("5 min", "less than 1 min"); the placeholder names the page data already carries, such as `(unnamed)`, pass through.
- Data keyed by a variable name is a list, never an object: settings are `[{"key":..,"value":..}]`, per-day data is `[{"date":..,...}]`. An empty result is `[]`.
- Every JSON response: `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`, encoded with `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE`.
- Errors use `ApiError::response`: 400 `invalid_request`, 404 `not_found`.
- A query parameter that is not a string (`?days[]=1`) counts as absent.
- The web console looks and behaves as before; existing UI tests pass unchanged.
- Strict TDD: write the test, see it fail, implement, see it pass, commit.
- Tests run only through `server/scripts/test-gate.sh` (disposable database). Subset: `cd server && GATE_SKIP_ASSETS=1 GATE_PHPUNIT_ARGS="--filter=/NameA|NameB/" bash scripts/test-gate.sh` (no inner quotes). Never run PHPUnit any other way.
- PHPStan alone (no database): `cd server && MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -w /app wytgate-php:local vendor/bin/phpstan analyse --no-progress` (the gate builds that image). Every task runs it before committing; expected `[OK] No errors`.
- Commits end with the attribution line given to the executing session.

## Review Focus

1. A window title with invalid UTF-8 (the database cuts by bytes) must give 200 with a replacement character, not 500.
2. A fresh install (no children, devices or activity) must give 200 and empty lists on every route.
3. A child named with a space and accents (`Ana María`) must be found at `/children/Ana%20Mar%C3%ADa`.
4. Array query parameters (`?days[]=`, `?history[]=`, `?regex[]=`) must not cause a 500.
5. Out-of-range numbers (`?days=100000`, `?history=0`, `?history=-3`) are clamped, as the pages do.

## File structure

| Path (under `server/`) | Responsibility |
|---|---|
| `src/Application/Api/ParentApi.php` | The interface: one method per read |
| `src/Application/Api/LocalParentApi.php` | Delegates each method to its reader |
| `src/Application/Api/Read/*Reader.php` | One per route: gathers and shapes data |
| `src/Application/Api/Read/{ChildStatusData,AccountData,AccessScopeData}.php` | Shapes shared by several readers (static functions) |
| `src/Application/Query/DeviceListQuery.php` | Devices and accounts, moved out of `GetIndex` |
| `src/Application/Query/PatternPreviewQuery.php` | Moved out of `GetPatternPreviewAction` |
| `src/Application/Query/ActivityExport.php`, `ActivityExportRequest.php` | CSV export with its audit line, moved out of `GetActivityExportAction` |
| `src/Application/Action/Api/Get*Action.php` | One controller per route |
| `src/Application/Action/Api/JsonResponse.php` | The one place that writes API JSON |
| `tests/Integration/ParentApiTestCase.php` | Token and GET helpers |

---

### Task 1: One device list for page and API

**Files:**
- Create: `src/Application/Query/DeviceListQuery.php`
- Modify: `src/Application/Action/GetIndex.php`, `bootstrap/setups/services.php` (the `GetIndex` definition)
- Test: `tests/Unit/DeviceListQueryTest.php`

**Interfaces:**
- Produces: `DeviceListQuery::__construct(DeviceRepositoryInterface $devices, DeviceAccountRepositoryInterface $accounts, UninstallCodeRepositoryInterface $uninstallCodes, ClientPackageService $packages)`; `devices(): list<array<string,mixed>>`; `unassignedAccounts(array $devices): list<array<string,mixed>>`. Both return exactly the arrays `GetIndex::deviceViews()` and `GetIndex::unassignedAccounts()` return today (camelCase keys).
- `GetIndex::__construct(Twig, AdminViewService, Clock, ?RetentionServiceInterface = null, ?ClientConfigService = null, ?AuditLogQuery = null, ?DeviceListQuery $deviceList = null, ?ClientPackageService = null)`. The first five stay in place (`tests/Unit/AdminViewTest.php` passes them by position).

- [ ] **Step 1: Failing test** `DeviceListQueryTest` with mocked repositories (use `createStub`, not `createMock`, where nothing is expected):
  - `testRevokedDeviceWithAUsedUninstallCodeIsMarkedUninstalled`: `$view['uninstalled'] === true`.
  - `testDeviceCarriesItsAccounts`: `$view['accounts'][0]['childId'] === 'u1'`.
  - `testUnassignedAccountNamesItsDevice`: `deviceName` is the device's name, `'(unknown device)'` for a device id not in the list.
- [ ] **Step 2: Run** the subset `--filter=/DeviceListQueryTest/`. Expected: FAIL, class not found.
- [ ] **Step 3: Move** the two private methods from `GetIndex` into `DeviceListQuery` unchanged, and add `->constructorParameter('deviceList', get(DeviceListQuery::class))` in place of the three removed ones.
- [ ] **Step 4: Run** `--filter=/DeviceListQueryTest|AdminViewTest|DeviceUiTest|AccountMappingUiTest|ContainerWiringTest/` and PHPStan. Expected: PASS.
- [ ] **Step 5: Commit** `refactor(server): one device list for the console and the API`.

---

### Task 2: The `ParentApi` boundary and `GET /overview`

**Files:**
- Create: `src/Application/Api/{ParentApi,LocalParentApi}.php`, `src/Application/Api/Read/{OverviewReader,ChildStatusData,AccountData}.php`, `src/Application/Action/Api/{JsonResponse,GetOverviewAction}.php`, `tests/Integration/ParentApiTestCase.php`, `tests/Integration/ParentApiOverviewTest.php`
- Modify: `src/Application/ViewModel/{ChildStatusView,BudgetStatusView}.php`, `src/Application/Query/DashboardQueryService.php`, `src/Application/Action/Api/GetTokenAction.php` (use `JsonResponse`), `bootstrap/routes.php`, `bootstrap/setups/services.php` (`ParentApi` => `get(LocalParentApi::class)`)

**Interfaces:**
- Consumes: `DeviceListQuery` (Task 1).
- Produces:
  - `interface ParentApi { public function overview(): array; }` (later tasks add methods to it and to `LocalParentApi`).
  - `JsonResponse::ok(ResponseInterface $response, array $data): ResponseInterface`.
  - `ChildStatusData::from(ChildStatusView $status): array`; `AccountData::from(array $accountView): array` (input: one `DeviceAccountView::toArray()`, optionally with `deviceName`).
  - `ChildStatusView` gains last constructor parameter `?int $lastSeenAt = null`; `BudgetStatusView` gains last parameter `?int $limitId = null`; `DashboardQueryService` fills both, and adds `lastSeenAt` (int, parsed in the clock's time zone) to each unclassified row.
  - `ParentApiTestCase extends WebTestCase`: `token(App $app, TokenLevel $level = TokenLevel::Read): string`; `apiGet(App $app, string $path, string $secret): ResponseInterface` (puts the query string into `withQueryParams`); `json(ResponseInterface $r): array` (asserts 200, content type and `no-store` first).

`GET /overview` shape:

```json
{"date":"2026-12-11","time_zone":"America/Santiago",
 "children":[{"id":"ana","last_seen_at":1760000000,"live":true,
   "now":{"title":"..","class":"..","site":null},
   "client_error":"",
   "limits":[{"limit_id":3,"name":"Games","remaining_seconds":600,"locked":false,"unlimited":false,"opens_at":null}]}],
 "attention":[
   {"type":"client_error","child":"ana","message":".."},
   {"type":"limit_locked","child":"ana","limit_id":3,"limit":"Games"},
   {"type":"unclassified","child":"ana","app":"..","seconds":720},
   {"type":"unassigned_account","account_id":4,"name":"..","device":".."}]}
```

`now` is `null` when not live. `attention` follows the "Needs attention" section of `index.twig`: per child its error then its locked limits, then the first 5 unclassified rows overall, then the unassigned accounts.

- [ ] **Step 1: Failing tests** in `ParentApiOverviewTest` (seed data the way `ChildHistoryUiTest` and `DeviceUiTest` do):
  - `testFreshInstallHasNoChildrenAndNoAttention`: `children === []`, `attention === []`, `date` and `time_zone` equal the container `Clock`'s.
  - `testChildStatusAndLimits`: the child's limits carry the right `limit_id`; a limit with 10 daily minutes and no activity has `remaining_seconds === 600`, `unlimited === false`.
  - `testAttentionListsErrorLockedLimitUnclassifiedAndUnassignedAccount`: the four `type` values, in that order.
  - `testInvalidUtf8TitleDoesNotBreakTheAnswer`: live title `"caf\xC3"` → 200, `now.title === "caf\u{FFFD}"`.
  - `testReadTokenIsEnoughAndNoTokenIsRefused`: 200, and 401 without the header.
- [ ] **Step 2: Run** `--filter=/ParentApiOverviewTest/`. Expected: FAIL (404).
- [ ] **Step 3: Implement.** `OverviewReader::read(): array` uses `UserRepositoryInterface::findAll()`, `DashboardQueryService::getView($users)`, `DeviceListQuery`, `Clock`.
- [ ] **Step 4: Run** `--filter=/ParentApi|AdminViewTest|DashboardQuery/` and PHPStan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): parent API overview`.

---

### Task 3: `GET /children/{id}`

**Files:**
- Create: `src/Application/Api/Read/{ChildReader,AccessScopeData}.php`, `src/Application/Action/Api/GetChildAction.php`, `tests/Integration/ParentApiChildTest.php`
- Modify: `ParentApi`, `LocalParentApi`, `bootstrap/routes.php`, `src/Application/Query/ActivityHistoryService.php` (add int `from` and `to` to each entry)

**Interfaces:**
- Consumes: `ChildStatusData`, `AccountData`, `DeviceListQuery`, `JsonResponse`, `ParentApiTestCase`.
- Produces: `ParentApi::child(string $id, int $historyPage): ?array` (null: no such child); `AccessScopeData::from(array $scope): array` (input: `ClientConfigService::accessScope()`; `lists` always has the six keys `block_site, allow_site, block_app, allow_app, except_site, except_app`).

Shape of `GET /children/{id}?history=1`:

```json
{"id":"ana",
 "status":{"...":"as one element of overview children, without id"},
 "limits":[{"limit_id":3,"name":"Games","is_total":false,"settings":[{"key":"minutes_day","value":"10"}]}],
 "settings":[{"key":"..","value":".."}],
 "access":{"lists":{"block_site":[{"key":"..","pattern":"..","until":null}]},"only_allowed_sites":false,"only_allowed_apps":false,"time_up":"","on_return":""},
 "accounts":[{"account_id":4,"device_id":1,"sid":"..","name":"..","mode":"tracked","child":"ana","first_seen_at":0,"last_seen_at":0,"device":".."}],
 "history":{"page":1,"has_older":false,"days":[{"date":"2026-12-11","entries":[{"from":0,"to":0,"class":"..","title":"..","site":null,"device":null,"process":null,"path":null,"url":null}]}]}}
```

- [ ] **Step 1: Failing tests** in `ParentApiChildTest`:
  - `testChildWithLimitsAccessListsAccountsAndHistory`: each section has the seeded values; history entry has no `time` or `duration` key.
  - `testUnknownChildIsNotFound`: 404, `error.code === "not_found"`.
  - `testNameWithSpaceAndAccentsIsFound`: `/children/Ana%20Mar%C3%ADa` → 200, `id === "Ana María"`.
  - `testHistoryPageIsClampedAndArrayParameterIgnored`: `?history=0`, `?history=-3`, `?history[]=2` each give `history.page === 1`.
- [ ] **Step 2: Run** `--filter=/ParentApiChildTest/`. Expected: FAIL (404 on the first test).
- [ ] **Step 3: Implement.** `ChildReader::read(string $id, int $historyPage): ?array`, using `DashboardQueryService::getView([$user])`, `ConfigRepositoryInterface::findAllLimitConfigsForUsers([$id])` and `getUserConfig($id)`, `ClientConfigService::accessScope($id)`, `DeviceListQuery`, `ActivityHistoryService::page`.
- [ ] **Step 4: Run** `--filter=/ParentApiChildTest|ChildHistory|ActivityHistory/` and PHPStan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): parent API child details`.

---

### Task 4: `/activity`, `/activities`, `/settings`, `/devices`

**Files:**
- Create: `src/Application/Api/Read/{ActivityReader,ActivitiesReader,SettingsReader,DevicesReader}.php`, `src/Application/Action/Api/{GetActivityAction,GetActivitiesAction,GetSettingsAction,GetDevicesAction}.php`, `tests/Integration/ParentApiListsTest.php`
- Modify: `ParentApi`, `LocalParentApi`, `bootstrap/routes.php`

**Interfaces:**
- Consumes: `AccountData`, `AccessScopeData`, `DeviceListQuery`, `JsonResponse`.
- Produces: `ParentApi::activity(): array`, `activities(): array`, `settings(): array`, `devices(): array`.

Shapes:

```json
/activity    {"recent":[{"child":"..","from":0,"to":0,"class":"..","title":"..","site":null,"device":null,"process":null,"path":null,"url":null}],
              "unclassified":[{"child":"..","app":"..","seconds":0,"title":"..","titles":[".."],"last_seen_at":0,"devices":[".."],"programs":[{"process":"..","path":null,"url":null}]}],
              "sites":[{"child":"..","site":"..","seconds":0,"last_seen_at":0,"devices":[],"programs":[]}]}
/activities  {"activities":[{"id":1,"name":"..","patterns":[{"id":1,"kind":"title","regex":"..","priority":0,"usable":true}],"limits":[{"limit_id":3,"child":"ana","name":"Games"}]}]}
/settings    {"global":[{"key":"..","value":".."}],"access":{"...":"as in the child"},"unassigned_daily_minutes":30,
              "retention":{"days":null,"next_cutoff":null,"last_run_at":null,"last_cutoff":null},
              "client":{"settings":[{"key":"..","value":15}],"ignore_processes":[".."],"watch_processes":[{"process":"..","title":".."}]}}
/devices     {"devices":[{"device_id":1,"name":"..","status":"active","child":null,"created_at":0,"last_seen_at":null,"client_version":null,"outdated":false,"update":null,"update_version":null,"uninstalled":false,"accounts":[]}],
              "unassigned_accounts":[],"client_package":{"file_name":"..","version":null,"size":0,"modified_at":0,"sha256":"..","kind":"msi"}}
```

`client_package` is `null` without an installer; its server path never appears. `programs` in the page data is a map keyed by process: emit its values as a list.

- [ ] **Step 1: Failing tests** in `ParentApiListsTest`:
  - `testFreshInstallGivesEmptyLists`: the four routes give 200; `recent`, `unclassified`, `sites`, `devices`, `unassigned_accounts` are `[]`.
  - `testActivityListsRecentUnclassifiedAndSites`.
  - `testActivitiesCarryPatternsAndTheLimitsTheyCountAgainst`.
  - `testSettingsCarryGlobalAccessRetentionAndClientSettings`.
  - `testDevicesCarryAccounts`.
- [ ] **Step 2: Run** `--filter=/ParentApiListsTest/`. Expected: FAIL (404).
- [ ] **Step 3: Implement** the four readers from the same services `GetIndex` uses (`DashboardQueryService`, `ClassRepositoryInterface`, `ClassificationRepositoryInterface::findAllGroupedByClassId`, `ClassLimitMappingRepositoryInterface`, `ConfigRepositoryInterface`, `ClientConfigService`, `RetentionServiceInterface::getStatus`, `DeviceListQuery`, `ClientPackageService::latest`).
- [ ] **Step 4: Run** `--filter=/ParentApi/` and PHPStan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): parent API activity, activities, settings and devices`.

---

### Task 5: `/alerts`, `/trends`, `/report`, `/suggestions`, `/audit`

**Files:**
- Create: `src/Application/Api/Read/{AlertsReader,TrendsReader,ReportReader,SuggestionsReader,AuditReader}.php`, matching `src/Application/Action/Api/Get*Action.php`, `tests/Integration/ParentApiReportsTest.php`
- Modify: `ParentApi`, `LocalParentApi`, `bootstrap/routes.php`, `bootstrap/setups/reports-alerts.php` (build `AlertsReader` with `$c->get('mail.settings') !== null`, as `GetAlertsAction` is)

**Interfaces:**
- Produces: `ParentApi::alerts(): array`, `trends(?int $days): array`, `report(): array`, `suggestions(): array`, `audit(): array`.

Shapes:

```json
/alerts      {"alerts":[{"id":1,"type":"time_request","message":"..","created_at":0}],
              "rules":{"limit_reached":true,"offline_minutes":60,"unclassified_minutes":30},"email_configured":false}
/trends      {"days":14,"children":[{"child":"ana","total_seconds":0,"last_7_seconds":0,"average_seconds":0,"per_day":[{"date":"..","seconds":0}]}]}
/report      {"from":0,"to":0,"children":[{"child":"ana","active_seconds":0,"by_class":[{"name":"..","seconds":0}],"top_sites":[{"site":"..","seconds":0}]}]}
/suggestions {"window_days":14,"suggestions":[{"name":"..","pattern":"..","seconds":0,"title_count":1,"examples":[".."]}]}
/audit       {"entries":[{"id":1,"at":0,"action":"..","subject":"..","detail":"..","parent":"mum","token":null}]}
```

Limits as on the pages: `unacknowledged(200)`, `latest(50)`; `trends` uses `ActivityTrendService::clampDays` and `DEFAULT_DAYS`, and takes its numbers from `getChart()` (drop the drawing coordinates).

- [ ] **Step 1: Failing tests** in `ParentApiReportsTest`:
  - `testFreshInstallGivesEmptyLists`.
  - `testAlertsListOpenAlertsAndRules`: an acknowledged alert is absent.
  - `testTrendsClampDaysAndIgnoreArrays`: `?days=100000` gives `days` = the service's maximum; `?days[]=3` gives `DEFAULT_DAYS`; `per_day` has `days` elements.
  - `testReportSuggestionsAndAudit`: seeded activity appears in report and suggestions; an audit entry made with a token has `token` = its name.
- [ ] **Step 2: Run** `--filter=/ParentApiReportsTest/`. Expected: FAIL (404).
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `--filter=/ParentApi|ChartsAndExport|AlertsAndReport|ContainerWiring/` and PHPStan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): parent API alerts, trends, report, suggestions and audit`.

---

### Task 6: Pattern preview, pattern check and CSV export

**Files:**
- Create: `src/Application/Query/{PatternPreviewQuery,ActivityExport,ActivityExportRequest}.php`, `src/Application/Action/Api/{GetPatternPreviewAction,GetPatternCheckAction,GetActivityExportAction}.php`, `tests/Integration/ParentApiPatternsAndExportTest.php`
- Modify: `src/Application/Action/{GetPatternPreviewAction,GetActivityExportAction}.php`, `ParentApi`, `LocalParentApi`, `bootstrap/routes.php`, `resources/views/index.twig:531`, `src/Infrastructure/I18n/lang/es.php:244`

**Interfaces:**
- Consumes: `TokenIdentity::get()`, `RequireParentToken::TOKEN_ATTRIBUTE`.
- Produces:
  - `PatternPreviewQuery::preview(array $query): array{pattern:string,days:int,total:int,matched:int,titles:list<string>}`; throws `InvalidArgumentException` for an unusable pattern. Same parameters as the page: `mode`, `words`, `whole`, or `regex`.
  - `ActivityExportRequest::open(?string $childId, int $days, ?int $parentId): ?ActivityExport` (null: unknown child). Records the `ExportActivityCsv` audit line with `TokenIdentity`'s token id. `ActivityExport` has readonly `string $fileName` and `iterable $lines`.
  - `ParentApi::patternPreview(array $query): array`, `patternCheck(string $regex): ?string` (the reason it is unusable, or null), `exportActivity(?string $childId, ?int $days, ?int $parentId): ?ActivityExport`.

Routes and answers:
- `/patterns/preview` → the array above; bad pattern → 400 `invalid_request` with the exception message.
- `/patterns/check?regex=` → `{"usable":true,"reason":null}` or `{"usable":false,"reason":".."}`, 200 both. The regex is trimmed first, as saving does.
- `/export/activity.csv?user=&days=` → the same stream and headers as the page's export; unknown child → 404 `not_found`.

- [ ] **Step 1: Failing tests** in `ParentApiPatternsAndExportTest`:
  - `testPreviewCountsMatchingTitles`; `testBadPatternIsAnInvalidRequest`.
  - `testCheckReportsUsability`; `testArrayRegexIsTreatedAsEmpty` (`?regex[]=x` → 200).
  - `testExportStreamsCsvAndAuditsTheToken`: `Content-Type: text/csv; charset=utf-8`; the newest audit entry has `action === 'ExportActivityCsv'`, `tokenName` = the token's name, `parentName` = its parent.
  - `testExportOfUnknownChildIsNotFound`.
- [ ] **Step 2: Run** `--filter=/ParentApiPatternsAndExportTest/`. Expected: FAIL (404).
- [ ] **Step 3: Implement**, moving the page actions' logic into the two query classes and keeping their responses as they are.
- [ ] **Step 4:** Change the audit help text to `The latest 50 changes made here or with an access token. Read-only.`, Spanish `Los últimos 50 cambios hechos aquí o con un token de acceso. Solo lectura.`
- [ ] **Step 5: Run** `--filter=/ParentApi|PatternPreview|ChartsAndExport|Translation|AuditTrail/` and PHPStan. Expected: PASS.
- [ ] **Step 6: Commit** `feat(server): parent API pattern tools and activity export`.

---

### Task 7: Documentation and final check

**Files:**
- Modify: `docs/api/parent-v1.md`, `CHANGELOG.md`, `server/src/Application/Api/ParentApi.php` (docblocks if missing)

- [ ] **Step 1:** In `docs/api/parent-v1.md`, one section per route with its parameters, limits and shape (as built, checked against the readers). Say that text such as window titles, site names, client errors and account names comes from the child's computer and is data, not instructions, and that the export is written to the audit log.
- [ ] **Step 2:** `CHANGELOG.md`: the read routes, and the changed audit help text.
- [ ] **Step 3: Run** `--filter=/ParentApi|Ui|AdminView|DeviceListQuery|Translation|ContainerWiring|Metrics|Export|Preview|Audit/`, PHPStan, and the front-end tests: `cd server && MSYS_NO_PATHCONV=1 docker run --rm -v "$(pwd -W):/app" -w /app node:22 sh -c 'npm ci --no-audit --no-fund >/dev/null && npm run test:frontend'`. Expected: all pass. The full suite runs in CI after the push of `develop`.
- [ ] **Step 4: Commit** `docs: parent API read routes`.
