# Parent API step 1: Access Tokens Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A signed-in parent can create, list and revoke access tokens, and a token authenticates against `/api/parent/v1`.

**Architecture:** A `ParentToken` aggregate with a repository and a service holding all token rules; creation and revocation are commands (so they are audited); a bearer middleware identifies the token and records it for the audit log. One route, `GET /api/parent/v1/token`, proves it end to end.

**Tech Stack:** PHP 8.4, Slim 4, PHP-DI, Twig, MySQL 8, PHPUnit, PHPStan. Paths below are relative to `server/` unless they start with `docs/` or are `CHANGELOG.md`.

**Spec:** `docs/superpowers/specs/2026-12-10-parent-api-and-mcp-design.md`

## Later plans (not in this one)

| Plan | Delivers |
|---|---|
| 2 | `ParentApi` reads and the `GET` routes |
| 3 | Action catalogue, `perform`, `POST` routes, per-action token levels, `grantMinutes` |
| 4 | MCP server (`mcp/`) |
| 5 | Web pages moved onto `ParentApi`, architecture test |

## Global Constraints

- Token format: `wyt_pat_` + 32 random bytes, base64url. Shown once. Only its SHA-256 hash is stored.
- Levels: `read` (preselected), `daily`, `manage`; each includes the ones before it.
- Expiry: default 90 days; the choices are 30, 90, 365 (no "never").
- Tokens are created, listed and revoked only on the web console (session + CSRF), never through the API.
- API and token pages exist only with `AUTH_MODE=session`; in `proxy` mode they are 404.
- The API reads `Authorization: Bearer`, ignores session cookies, and errors as `{"error":{"code","message"}}`.
- Every user-visible string goes through `t()` and gets a Spanish entry in `src/Infrastructure/I18n/lang/es.php`.
- Every POST form calls `{{ csrf_field() }}`.
- Tests run only through `scripts/test-gate.sh` (disposable database), in a separate subagent.
- Strict TDD: see each test fail before writing the code. Commits end with the `Co-Authored-By` line.
- Work on `feature/parent-api`.

## Review Focus

- A malformed `Authorization` header (lower-case `bearer`, no token, 5000 characters, a session cookie only) must give 401 or work, never 500. (Task 4)
- A token is dead at the exact second of `expires_at`, not one second later. (Task 2)
- A name with accents, or over 64 bytes (columns are latin1, so bytes count), must round-trip or be refused with a message, never be cut or give 500. (Tasks 2 and 5)
- Revoking twice, or an unknown id, changes nothing and does not fail; the first revocation time stays. (Task 1)
- A forged form value for level or days is a 400 with a message, not a token with odd powers. (Task 5)

---

### Task 1: Level, entity, table, repository

**Files:**
- Create: `src/Domain/Security/TokenLevel.php`, `src/Domain/Entity/ParentToken.php`, `src/Domain/Repository/ParentTokenRepositoryInterface.php`, `src/Infrastructure/Persistence/PdoParentTokenRepository.php`
- Modify: `src/Infrastructure/Persistence/DatabaseInitializer.php` (table list near line 12, new `CREATE TABLE` after `parents`), `bootstrap/setups/services.php` (next to `ParentRepositoryInterface`, line ~814), `scripts/test-gate.sh`
- Test: `tests/Unit/TokenLevelTest.php`, `tests/Integration/PdoParentTokenRepositoryTest.php`

**Interfaces (produces):**
- `enum TokenLevel: string { Read='read'; Daily='daily'; Manage='manage'; }` with `allows(TokenLevel $required): bool`
- `final class ParentToken` — readonly `?int $id, int $parentId, string $name, TokenLevel $level, string $tokenHash, int $createdAt, int $expiresAt, ?int $lastUsedAt = null, ?int $revokedAt = null, ?string $parentName = null`; `isUsable(int $now): bool`
- `ParentTokenRepositoryInterface`: `add(ParentToken): ParentToken` (returns it with id), `findByHash(string $hash): ?ParentToken`, `all(): array` (newest first, with `parentName`), `revoke(int $id, int $at): void`, `touch(int $id, int $at): void`
- Table `parent_tokens`: `id` auto PK; `parent_id INT NOT NULL` FK `parents(id) ON DELETE CASCADE`; `name VARCHAR(64) NOT NULL`; `level VARCHAR(8) NOT NULL`; `token_hash CHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL` unique; `created_at`, `expires_at BIGINT NOT NULL`; `last_used_at`, `revoked_at BIGINT DEFAULT NULL`

- [ ] **Step 1: Let the gate run a subset.** In `scripts/test-gate.sh`, pass `-e GATE_PHPUNIT_ARGS` to the test container; when it is non-empty run only `vendor/bin/phpunit $GATE_PHPUNIT_ARGS` (PHPStan would stop a red test that names a missing class), otherwise run as today. Verify: `GATE_SKIP_ASSETS=1 GATE_PHPUNIT_ARGS="--filter AuthModeTest" bash scripts/test-gate.sh` passes and prints no PHPStan output. Commit `test: let the gate run a PHPUnit subset`.

- [ ] **Step 2: Write the failing tests**

```php
// TokenLevelTest
public function testEachLevelIncludesTheOnesBeforeIt(): void
{
    $this->assertTrue(TokenLevel::Manage->allows(TokenLevel::Daily));
    $this->assertTrue(TokenLevel::Daily->allows(TokenLevel::Read));
    $this->assertTrue(TokenLevel::Read->allows(TokenLevel::Read));
    $this->assertFalse(TokenLevel::Read->allows(TokenLevel::Daily));
    $this->assertFalse(TokenLevel::Daily->allows(TokenLevel::Manage));
}

// PdoParentTokenRepositoryTest extends WebTestCase
public function testStoresAndFindsByHashWithTheParentName(): void
{
    $repo = new PdoParentTokenRepository($this->connection);
    $parent = $this->createParent('mum');
    $added = $repo->add(new ParentToken(null, (int) $parent->id, 'Mamá laptop', TokenLevel::Daily, str_repeat('a', 64), 100, 200));

    $found = $repo->findByHash(str_repeat('a', 64));

    $this->assertSame($added->id, $found?->id);
    $this->assertSame('Mamá laptop', $found->name);
    $this->assertSame(TokenLevel::Daily, $found->level);
    $this->assertSame('mum', $repo->all()[0]->parentName);
    $this->assertNull($repo->findByHash(str_repeat('b', 64)));
}

public function testRevokingAgainKeepsTheFirstTimeAndUnknownIdsAreIgnored(): void
{
    // add one token (id $id), then:
    $repo->revoke($id, 150);
    $repo->revoke($id, 160);
    $repo->revoke(999999, 160);

    $this->assertSame(150, $repo->all()[0]->revokedAt);
}

public function testTouchRecordsTheLastUse(): void
{
    $repo->touch($id, 170);
    $this->assertSame(170, $repo->all()[0]->lastUsedAt);
}

public function testARemovedParentTakesTheirTokensWithThem(): void
{
    $this->connection->rawQuery('DELETE FROM parents');
    $this->assertSame([], $repo->all());
}
```

- [ ] **Step 3: Run** `GATE_SKIP_ASSETS=1 GATE_PHPUNIT_ARGS="--filter '/TokenLevel|PdoParentToken/'" bash scripts/test-gate.sh`. Expected: FAIL, classes not found. (If the quoted regex does not survive word splitting, run `--filter Token`.)
- [ ] **Step 4: Implement** the files in Interfaces, following `PdoParentRepository` for the PDO style; add `parent_tokens` to the initializer's table list.
- [ ] **Step 5: Run** the same command. Expected: PASS.
- [ ] **Step 6: Commit** `feat(server): parent access token storage`.

### Task 2: Token rules

**Files:**
- Create: `src/Application/Service/ParentTokenService.php`, `tests/Support/InMemoryParentTokenRepository.php`
- Test: `tests/Unit/ParentTokenServiceTest.php`

**Interfaces:**
- Consumes: Task 1; `Domain\Clock`, `Domain\Security\Base64Url`.
- Produces: `ParentTokenService(ParentTokenRepositoryInterface $tokens, Clock $clock)` with constants `PREFIX='wyt_pat_'`, `DAYS=[30,90,365]`, `DEFAULT_DAYS=90`, `MAX_NAME_BYTES=64`; `issue(int $parentId, string $name, TokenLevel $level, int $days): string` (returns the secret); `authenticate(string $secret): ?ParentToken` (touches on success); `all(): array`; `revoke(int $id): void`.
- `issue` trims the name and throws `InvalidArgumentException`: `'Give the token a name.'`, `'Use a shorter name.'`, `'Choose 30, 90 or 365 days.'`.

- [ ] **Step 1: Write the failing tests** (clock frozen at `@1000`):

```php
public function testIssuesAPrefixedSecretAndStoresOnlyItsHash(): void
{
    $secret = $this->service->issue(7, '  laptop ', TokenLevel::Read, 90);

    $this->assertStringStartsWith('wyt_pat_', $secret);
    $this->assertSame(strlen('wyt_pat_') + 43, strlen($secret));
    $stored = $this->tokens->all()[0];
    $this->assertSame(hash('sha256', $secret), $stored->tokenHash);
    $this->assertSame('laptop', $stored->name);
    $this->assertSame(1000 + 90 * 86400, $stored->expiresAt);
}
```

Plus, each its own test:
- `authenticate($secret)` returns the token and sets `lastUsedAt` to the clock time.
- `authenticate` returns null for: `''`, the secret without prefix, a changed last character, `str_repeat('x', 5000)`, a revoked token.
- With the clock at `expiresAt - 1` the secret works; at `expiresAt` it returns null.
- `issue` throws for name `'   '`, for `str_repeat('á', 33)` (66 bytes), and for days `0`, `91`, `100000`; `str_repeat('á', 32)` is accepted.

- [ ] **Step 2: Run** `--filter ParentTokenServiceTest` (through the gate, as above). Expected: FAIL.
- [ ] **Step 3: Implement** the service as in `EnrollmentTokenService`; reject secrets longer than 128 bytes or without the prefix before hashing.
- [ ] **Step 4: Run** again. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): parent access token rules`.

### Task 3: The audit log knows which token acted

**Files:**
- Create: `src/Application/Audit/TokenIdentity.php`
- Modify: `src/Domain/Audit/AuditLogger.php`, `src/Domain/Audit/AuditEntry.php`, `src/Infrastructure/Persistence/PdoAuditLog.php`, `src/Application/Audit/AuditingCommandBus.php`, `src/Infrastructure/Persistence/DatabaseInitializer.php`, `bootstrap/setups/services.php` (line ~765), `resources/views/index.twig` (audit table, line ~543), `es.php`
- Test: `tests/Unit/CommandAuditTest.php`, `tests/Integration/PdoAuditLogTest.php`

**Interfaces:**
- Consumes: `ParentToken` (Task 1).
- Produces: `final class TokenIdentity { set(ParentToken $token): void; get(): ?ParentToken }` (one shared instance per request); `AuditLogger::record(?int $parentId, string $action, string $subject, string $detail, int $at, ?int $tokenId = null): void`; `AuditEntry` gains `?string $tokenName = null`; `AuditingCommandBus` takes `TokenIdentity $identity` as a new last constructor argument. With a token set, parent and token ids come from the token; otherwise parent from the session and token null.

- [ ] **Step 1: Write the failing tests**

```php
// CommandAuditTest: the fake logger records the token id as a sixth column; update the existing expectation.
public function testATokensActionsAreRecordedForItsParentAndTheToken(): void
{
    $this->identity->set(new ParentToken(3, 7, 'laptop', TokenLevel::Daily, 'h', 1, 9000));

    $this->bus->dispatch(new AddUserCommand('kid'));

    $this->assertSame([7, 'AddUserCommand', 'kid', '{"userId":"kid"}', 5000, 3], $this->recorded[0]);
}

// PdoAuditLogTest
public function testNamesTheTokenThatActed(): void
{
    // add a parent and a token named 'laptop' through PdoParentTokenRepository
    $log->record((int) $parent->id, 'AddUserCommand', 'kid', '', 1, $token->id);
    $this->assertSame('laptop', $log->latest(1)[0]->tokenName);
}

public function testUpgradesAnAuditTableWithoutTheTokenColumn(): void
{
    $this->connection->rawQuery('ALTER TABLE audit_log DROP COLUMN token_id');
    $this->initializer->initialize();
    (new PdoAuditLog($this->connection))->record(null, 'X', '', '', 1);
    $this->assertNull((new PdoAuditLog($this->connection))->latest(1)[0]->tokenName);
}
```

- [ ] **Step 2: Run** `--filter Audit`. Expected: FAIL.
- [ ] **Step 3: Implement.** Column `token_id INT DEFAULT NULL`, added by a guarded `ALTER` like `alerts.pushed_at` (no foreign key). `latest()` left-joins `parent_tokens`. In the console table the Parent cell reads `t('{name} (via {token})', ...)` when `tokenName` is set; Spanish `'{name} (vía {token})'`.
- [ ] **Step 4: Run** again. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): audit entries name the access token`.

### Task 4: Bearer authentication and `GET /api/parent/v1/token`

**Files:**
- Create: `src/Infrastructure/Http/RequireParentToken.php`, `src/Application/Action/Api/GetTokenAction.php`
- Modify: `bootstrap/routes.php` (group `/api/parent/v1`, registered only when `$sessionAuth`), `src/Infrastructure/Http/MetricsMiddleware.php` (`routeGroup`: any path starting `/api/parent/` is `'parent_api'`)
- Test: `tests/Integration/ParentApiTokenTest.php`, `tests/Unit/MetricsTest.php`

**Interfaces:**
- Consumes: `ParentTokenService::authenticate`, `TokenIdentity::set`.
- Produces: `RequireParentToken` middleware with `public const TOKEN_ATTRIBUTE = 'parentToken'` (request attribute holding the `ParentToken`); it applies to the whole group, so later routes inherit it.
- Response 200: `{"name": string, "level": "read"|"daily"|"manage", "expires_at": int}`, `Cache-Control: no-store`.
- Failure: `ApiError::response(..., 401, 'unauthorized', 'A valid access token is required.')` with `WWW-Authenticate: Bearer realm="parent-api"` and `Cache-Control: no-store`.

- [ ] **Step 1: Write the failing tests** (`WebTestCase`; issue tokens with `ParentTokenService` over `PdoParentTokenRepository` and `SystemClock` or the app container):
  - `Bearer <secret>` → 200 with name, level, expires_at; also with lower-case `bearer`.
  - 401 with the JSON error for: no header, `Bearer` alone, `Basic abc`, a wrong secret, `Bearer ` + 5000 `x`, a revoked token, and a signed-in session (`$this->session->login`) with no header.
  - A 401 never redirects to `/login`.
  - `buildApp('proxy')`: the route is 404 (catch `Slim\Exception\HttpException` as `AuthModeTest` does).
  - `MetricsTest`: `routeGroup('/api/parent/v1/token') === 'parent_api'`.
- [ ] **Step 2: Run** `--filter '/ParentApiToken|Metrics/'`. Expected: FAIL.
- [ ] **Step 3: Implement.** Header match `/^Bearer\s+(\S+)$/i`, as in `GetMetricsAction`. No session start, no CSRF.
- [ ] **Step 4: Run** again, plus `--filter SessionProtectionTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(server): parent API authentication by access token`.

### Task 5: The console page

**Files:**
- Create: `src/Application/Command/CreateParentTokenCommand.php`, `RevokeParentTokenCommand.php`, `ParentTokenHandler.php`, `src/Application/Service/IssuedParentTokens.php`, `src/Application/Action/GetTokensAction.php`, `PostTokensAction.php`, `resources/views/tokens.twig`, `token-created.twig`
- Modify: `bootstrap/routes.php`, `bootstrap/setups/services.php` (register both handlers on the bus), `resources/views/app-header.twig`, `es.php`
- Test: `tests/Integration/ParentTokensUiTest.php`

**Interfaces:**
- Consumes: Task 2 service; `RequireParentSession::PARENT_ID_ATTRIBUTE`.
- Produces: `CreateParentTokenCommand(string $name, TokenLevel $level, int $days, int $parentId)` (this order, so the audit subject is the name; no property may contain "token", which the formatter redacts); `RevokeParentTokenCommand(int $id)`; `IssuedParentTokens::remember(string)/take(): ?string`.
- Routes, only when `$sessionAuth`, each with CSRF and session: `GET /tokens`, `POST /tokens` (fields `tokenName`, `tokenLevel`, `tokenDays`), `POST /tokens/{id}/revoke`.
- `POST /tokens` renders `token-created.twig` directly (no redirect, `Cache-Control: no-store`), like `PostDeviceAction`; revoke redirects 303 to `/tokens`.

**Page:** `app-header` with `current: 'tokens'`, the footer, and a `config-table` of name, level, parent, created, expires, last used, state (active / expired / revoked) with a text "Revoke" button on active rows. All parents see and may revoke all tokens. The form: name, level select (`read` preselected), days select (90 preselected). Level help text: Read — "See everything, change nothing"; Daily — "Give minutes, block, allow and answer time requests, for today only"; Manage — "Also change limits, activities, block lists and settings". The created page shows the secret in `<code class="token-code">` with the copy button used by `device-added.twig`. Header link "Access tokens" appears only when `authMode == 'session'`.

- [ ] **Step 1: Write the failing tests**
  - Create (`name=laptop`, `level=daily`, `days=30`) → 200, `no-store`, body holds a `wyt_pat_…` secret that `GET /api/parent/v1/token` then accepts; `GET /tokens` lists `laptop` and does not contain the secret.
  - The audit log has `CreateParentTokenCommand` with subject `laptop`, and its detail does not contain `wyt_pat_`.
  - Revoke → 303 to `/tokens`; the secret then gets 401; audit has `RevokeParentTokenCommand`.
  - `tokenLevel=root`, `tokenDays=7`, `tokenName=''`, and a 33-`á` name → 400 `text/plain`, no row created.
  - Name `Mamá` appears as `Mamá` on the page.
  - Anonymous GET and POST → 303 `/login`; POST without CSRF → 403; `proxy` mode → 404 and no "Access tokens" link on `/`.
- [ ] **Step 2: Run** `--filter ParentTokensUiTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** Parse the level with `TokenLevel::tryFrom`; null → `'Choose a level.'`.
- [ ] **Step 4: Run** `--filter '/ParentTokens|Preferences|Translation|FormsHaveCsrf|ContainerWiring/'`. Expected: PASS.
- [ ] **Step 5: Look at it** in a throwaway container (never the dev database): token page and created page, desktop and 375 px wide, light and dark; no sideways scroll.
- [ ] **Step 6: Commit** `feat(server): access tokens page`.

### Task 6: Documentation and full gate

**Files:**
- Create: `docs/api/parent-v1.md`
- Modify: `CHANGELOG.md` (Unreleased), `docs/operations.md`

- [ ] **Step 1:** `parent-v1.md`: base path, the header, the three levels, expiry, the error shape, `GET /token` with an example, and that the API needs `AUTH_MODE=session`. In `operations.md`: where to create and revoke tokens, and revoke any token that may have leaked. Changelog: one bullet for access tokens, one noting the schema migration runs on deploy.
- [ ] **Step 2: Full gate** `bash scripts/test-gate.sh` (~12 minutes, in a subagent). Expected: assets unchanged or rebuilt and committed, PHPStan clean, PHPUnit all pass.
- [ ] **Step 3: Commit** `docs: parent API access tokens`.
