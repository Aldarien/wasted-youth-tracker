# Client installer (P3-12)

Technical notes for whoever builds and maintains the Windows MSI. Parents read
[installing-client.md](installing-client.md) instead.

Status: everything is written and the logic is unit tested on Linux (`wyt-installer`,
`wyt-service::uninstall`). **The MSI itself has never been built or run**: there was no Windows
machine, so WiX, signing and every install/upgrade/uninstall behaviour are listed in
[`docs/client-parity.md`](../docs/client-parity.md).

## Layout

| Path | What |
|---|---|
| `client-rs/crates/installer/wix/main.wxs` | WiX 3 source (compiled by `candle`, linked by `light`) |
| `client-rs/crates/installer/src/` | `wyt_installer.dll`: the deferred actions (`WytEnroll`, `WytAuthorizeUninstall`), the wizard checks (`WytCheckInput`, `WytCheckCode`, `WytPrepareFinish`) and `friendly.rs` (checks and plain-language messages) |
| `client-rs/crates/installer/scripts/check-wix.py` | static check of `main.wxs` (no WiX needed) |
| `client-rs/crates/installer/scripts/build-msi.ps1` | build, sign, `candle` + `light`, sign the MSI |
| `client-rs/crates/installer/scripts/sign.ps1` | `signtool` with the CI secret |
| `.github/workflows/client-msi.yml` | builds on `windows-latest`, uploads the MSI |
| `client-rs/crates/service/src/uninstall.rs` | the client half of the uninstall code check |

## What the MSI does (P3-12.1)

* Installs `wyt-service.exe` and `wyt-helper.exe` into `C:\Program Files\Wasted Youth Tracker\`
  (ordinary users cannot write there: the service starts the helper in every session).
* Registers the service `WytService` (LocalSystem, start `auto`, restart after failure, 30 s).
  The service is started at install end only when the PC is enrolled (token given, or
  `%ProgramData%\WYT\service.toml` already exists); an unenrolled service would just exit.
* Locks `%ProgramData%\WYT` down to SYSTEM and Administrators with the custom action
  `WytSecureDataDir` (a protected DACL, no inheritance from `%ProgramData%`, which grants Users
  read). `util:PermissionEx` cannot do this: it only adds entries, and the first CI run showed
  Users and CREATOR OWNER left over. The action runs on every install, repair and upgrade and fails
  the install if it cannot. The service applies the same protected DACL itself whenever it opens
  its key store.

## Enrollment at install end (P3-12.2)

```
msiexec /i wasted-youth-tracker.msi /qn SERVER=https://wyt.example.org ENROLL_TOKEN=<token>
```

* Deferred custom action `WytEnroll`, scheduled after `InstallFiles` and before the service is
  registered and started. It runs the **same code as `wyt-service enroll`**
  (`wyt_service::app::run_enroll`, in-process), as LocalSystem.
* Failure (bad/used/expired token, server unreachable, missing `SERVER`) fails the install and rolls
  it back, with the reason in the installer message and exit code 1603.
* **The token is never logged.** It reaches the DLL only through the deferred `CustomActionData`
  (never a command line). the `Hidden='yes'` property attribute (WiX 3 rejects a literal `MsiHiddenProperties` property) covers `ENROLL_TOKEN`, `UNINSTALL_CODE` and the
  names of both actions, so Windows Installer masks them in `msiexec /l*v` logs, including the
  action data. The DLL never writes the token to any log or message, errors never echo the input
  (tests: `errors_never_echo_the_input`, `enroll::tests`), and `EnrollToken` is redacted in `Debug`.
  The manual check MI-6 greps a verbose log for the token.
* Idempotent: when `service.toml` already has a device id (repair, reinstall, upgrade with a token
  by mistake) the action succeeds without calling the server and **never replaces the key**.
* A token on the command line is visible to other processes on the PC while `msiexec` runs and in
  shell history. Parents run the command in an elevated window on the child's PC and should clear
  the history; the token is single use and expires (server side), which limits the damage.
  The wizard (below) avoids it: the token is pasted into a dialog. The one-click bootstrapper (P3-13) would remove the paste altogether.

## Upgrade (P3-12.5)

`MajorUpgrade` with a fixed `UpgradeCode` (`7B3F2A64-5C1E-4D8B-9A47-2E6C0D1F8B35`, never change it)
and a rising `Version` from `Cargo.toml`. The old version is removed first (`afterInstallInitialize`),
the new one installed. No MSI component owns anything under `%ProgramData%\WYT`, so `device.key`,
`service.toml` and the log are untouched: same key, same device id, no re-enrollment, no new
token. The old package's uninstall code check is skipped (`UPGRADINGPRODUCTCODE`). Downgrades are
refused. Run `msiexec /i new.msi /qn` (no properties) to upgrade.

## Parent-only uninstall (P3-12.3)

Goal: a child with an administrator account cannot remove the client from "Apps & features" or with
`msiexec /x` without a parent.

* Client (done): on a real removal (`REMOVE="ALL"` and not an upgrade) the deferred action
  `WytAuthorizeUninstall` runs first. It needs the property `UNINSTALL_CODE`:

  ```
  msiexec /x wasted-youth-tracker.msi /qn UNINSTALL_CODE=<code>
  ```

  It sends a **signed** `POST /v1/uninstall` with the device key (`wyt_service::uninstall`).
  Only a `2xx` lets the removal continue, after which `device.key` and `service.toml` are deleted.
  Any other answer, a missing code, or no connection fails the action and the whole removal rolls
  back (the service keeps running). A PC that was never enrolled needs no code.
* **Offline.** There is deliberately no offline code: a code that the PC could verify alone could be
  verified by the child too, so it would be a bypass. A PC without a connection to the server
  cannot be uninstalled with the code; connect it to any network that reaches the server (a phone
  hotspot works) and retry. If the server is gone for good, the parent first deletes or moves the
  device in the server database, then a local administrator removes the service by hand
  (`sc.exe stop WytService`, `sc.exe delete WytService`, delete the folders). This protects against a
  child with a standard account or one who does not know how to do that; it does not defend against
  a determined local administrator (see the threat notes in `IMPROVEMENT-PLAN.md`).
* **Apps and features** (and `msiexec /x` with a UI) open the same code dialog, `WytUninstallDlg`
  (see "Wizard and friendly messages"); without a UI the action fails with "Only a parent can
  remove ..." and the way is `UNINSTALL_CODE=<code>`.

### Server side (P3-12.6, done)

Implemented in `server/` (`UninstallCodeService`, table `uninstall_codes`, `PostDeviceUninstallCodeAction`,
`PostUninstallV1Action`) as specified below; the wire format is in `docs/api/v1.md` section 4.4 and
`docs/api/openapi.yaml`. Both sides are tested against `docs/api/fixtures/uninstall.json` (PHP:
`ApiContractFixturesTest`; Rust: `crates/service/tests/uninstall_fixture.rs`) and `e2e/run.sh` covers the
flow against the production image with `wyt-devclient uninstall`. Details that differ from the first
sketch: the code hash is `sha256("<device_id>:<normalized code>")` and a wrong guess for a live code is
counted (five burn it).

1. **Parent UI** (session auth, CSRF, parent role): `POST /devices/{id}/uninstall-code`.
   Creates a code and shows it once: 10 characters from an unambiguous alphabet in groups of 5
   (`K7QM2-9XWPD`), valid 30 minutes, single use, **only its SHA-256 stored** (like enrollment tokens),
   at most one live code per device (a new one replaces the old one), audit-logged
   (who, device, time). A "Uninstall code" button on the device card.
2. **Device API:** `POST /v1/uninstall`, signed like every device call (headers per `docs/api/v1.md`
   section on signing, `X-WYT-Device` required), body `{"code": "K7QM2-9XWPD"}` (case-insensitive,
   dashes and spaces ignored).
   * `200 {"ok": true}`: code matched and unused. The server consumes the code and **revokes the device**
     (so the removed client's key is dead and the parent UI shows it as "uninstalled").
   * `403 uninstall_code_invalid`: wrong or none issued. `403 uninstall_code_expired`.
     After 5 wrong codes for a device the live code is burned (a new one must be issued).
   * `401 device_revoked`/`unknown_device` as for the other device routes.
   * Add the route, fixtures and OpenAPI entry to `docs/api/` with the usual contract tests.

## Wizard and friendly messages (P3-12.7)

Decision: **WixUI with a custom dialog set** (`<UI Id='WytUI'>` in `main.wxs`), not a stock set
(`WixUI_InstallDir`, `WixUI_Minimal`) and not a custom native UI. Reasons: the stock sets have no
input page for a server address and a token; a hand-written UI (own EXE, WPF) is one more thing to
sign and maintain; WixUI is plain Windows Installer, so Apps and features, repair, upgrade and `/qn`
keep working. The set takes `WixUI_Common` and the stock dialogs `WelcomeDlg`, `VerifyReadyDlg`,
`MaintenanceWelcomeDlg`, `MaintenanceTypeDlg`, `CancelDlg` and `ExitDialog`, and adds three
dialogs. It needs `-ext WixUIExtension` (`build-msi.ps1` passes it to candle and light).

| Dialog | When | What |
|---|---|---|
| `WytServerDlg` | fresh install, unless the PC is already enrolled or `SERVER` and `ENROLL_TOKEN` were given | two edit boxes bound to `SERVER` and `ENROLL_TOKEN`; Next runs the immediate action `WytCheckInput` |
| `WytUninstallDlg` | removal of an enrolled PC without `UNINSTALL_CODE` | one edit box bound to `UNINSTALL_CODE`, explains where the parent gets the code; Next runs `WytCheckCode` |
| `WytInputErrorDlg` | a check failed | pops up `[WYT_INPUT_ERROR]`; the parent stays on the page |
| stock `ExitDialog` | end of install/removal | optional text (what to do next) and checkbox "Open the dashboard" (`WixShellExec` on `SERVER`), both filled by `WytPrepareFinish`, which runs when Install is pressed on `VerifyReadyDlg` |

Flow: Welcome, `WytServerDlg`, Ready, progress, Exit. Maintenance (double-click the installed MSI):
maintenance welcome/type, **Remove**, `WytUninstallDlg`, Ready. **Apps and features and
`msiexec /x`** start a removal with `REMOVE=ALL` and no maintenance pages, so the InstallUISequence
shows `WytUninstallDlg` itself (the maintenance page is skipped when `REMOVE="ALL"`); in that mode the
dialog has no Back and Next ends the dialog (`WixUI_InstallMode <> "Remove"`). Windows' own "are you
sure" prompt in Settings comes first. `ARPNOMODIFY` hides Change (nothing to choose).

Silent installs (`/qn`, `/qb`) run no dialogs: `SERVER`, `ENROLL_TOKEN` and `UNINSTALL_CODE` work as
before and are all that is needed. Passing both values with a full UI skips `WytServerDlg`.

**Checks before anything is installed** (`friendly.rs`, platform independent, unit tested): server
address shape (`https://host[/prefix]`), token shape (no spaces, at least 16 URL-safe characters, not
a URL), uninstall code shape, and `GET <server>/health` with a 5 s connect / 10 s total timeout.
Nothing secret is sent: a token or code cannot be verified without being used up, so the server's
verdict stays in the deferred actions at the end. The server address is normalized (trimmed,
trailing `/` removed) and written back to `SERVER`.

**Errors.** The deferred actions get the raw reason from `wyt_service` and pass it through
`explain_enroll_error` / `explain_uninstall_error`, which classify by the server's stable error codes
and the transport error text, and add "Nothing was installed/removed" and a "Technical detail" line
(never the token or code). The message goes to the installer's error channel (`MsiProcessMessage`),
so a full UI shows it in a dialog, `/qb` in a box, and the verbose log always has it; the action
still returns 1603, so the rollback is unchanged.

| Failure | Detected by | Shown as |
|---|---|---|
| wrong or used token | `token_invalid` | "wrong or was already used ... press Add device again" |
| expired token | `token_expired` | "has expired (24 hours)" |
| clock skew | `timestamp_out_of_window` | "date or time of this PC is wrong" |
| server unreachable | transport error | "cannot reach the server ..." |
| too many requests | `rate_limited`, 429 | "asked to slow down" |
| wrong, used or burned uninstall code | `uninstall_code_invalid` | "wrong or was already used ... five wrong tries cancel it" |
| expired uninstall code | `uninstall_code_expired` | "has expired (30 minutes)" |
| uninstall offline | transport error | "needs the server ... a hotspot is fine" |
| device revoked/unknown on the server | `device_revoked`, `unknown_device` | "server no longer accepts this PC" |
| not an administrator | `<Condition>Privileged</Condition>` | "must be installed or removed by a Windows administrator" (instead of only error 1925) |

Not covered: Windows adds its own "ended prematurely" page after a rolled back install
(`FatalError`); it cannot be silenced without replacing that dialog. The messages appear before it.
Server side: the "Add device" page shows the server address in its own copyable box and the
ready-made `msiexec ... /qn` line (`device-added.twig`, test in `DeviceUiTest`).

**Static check.** WiX cannot run on Linux, so `scripts/check-wix.py` (run with
`docker run --rm -v "$(pwd -W):/w" -w /w/client-rs python:3-slim python3 crates/installer/scripts/check-wix.py`)
proves that the XML is well formed and that every dialog, control, custom action and DLL export
referenced in `main.wxs` exists, that secrets are declared with `Hidden='yes'` and never
displayed, and that the build script loads both extensions. It cannot prove that candle/light accept
the file, that the stock `WixUI_Common` dialog ids are as assumed, or how the pages look: rows MI-25
to MI-40 of `docs/client-parity.md` cover that.

## Simpler flows considered (decision: keep the wizard for now)

Goal: fewer things for a parent to copy. Today: two pastes (address, token) into a wizard.

| | A. Wizard (built) | B. "Download installer" with the token baked into the MSI | C. Small signed bootstrapper (P3-13) |
|---|---|---|---|
| Parent does | download once, paste 2 values per PC | press the button, run the file | press the button, run the file |
| Server work | none (hint on the page) | rewrite the MSI per download | write the token into a copy of a signed EXE |
| Signature stays valid | yes | **no**: any change to the streams of a signed MSI breaks its Authenticode signature, so every download would need signing, i.e. the signing key on the web server | yes, if the token goes into the Authenticode *unsigned attribute* area (outside the hash) |
| Token exposure | pasted by hand, shown on screen | inside a file in Downloads, mail or backups (an `.mst` or a token in the file name leaks the same way) | inside a file in Downloads; single use and the 24 h limit bound it |
| New code | done | MSI editing on the PHP server (or a second build stage), caching, cleanup | second artifact (Burn bundle or small Rust EXE), PE attribute writer in PHP, signing, SmartScreen reputation of a new EXE, tests that the signature still validates |
| Server address | pasted | baked in | baked in |
| Failure modes | typos (now checked) | stale or reused file, file used on the wrong PC | same, plus the EXE must find and run the right MSI |

Recommendation: **ship A now** (done: no command line, validated input, one paste each, ready-made
values on the "Add device" page). If the pilot shows that pasting is still a problem, build **C**
(the existing P3-13): the MSI is signed once in CI, the web server needs no signing key, and the whole
flow becomes "download, double-click". **Do not build B**: it either breaks the signature or puts a
signing key on the web server, which the security model forbids (see "Code signing"). A middle step
without a new artifact exists (the MSI reads its own file name, `OriginalDatabase`, for the token,
and the server offers the same signed file under a token-bearing name); rejected for now because
browsers rename duplicate downloads and the token would sit in the downloads list.

## Code signing (P3-12.4)

`.github/workflows/client-msi.yml` signs `wyt-service.exe`, `wyt-helper.exe`, `wyt_installer.dll` and
then the MSI with `signtool` (SHA-256, RFC 3161 timestamp) using two **repository secrets**:
`WINDOWS_SIGN_PFX_BASE64` (the `.pfx`, base64) and `WINDOWS_SIGN_PFX_PASSWORD`. They exist only in the
CI secret store; the server never sees the key. `sign.ps1` decodes the `.pfx` to a random temp file,
signs, verifies with `signtool verify /pa` and deletes the file in a `finally`. Without the secrets
the workflow still builds and the artifact is named `...-UNSIGNED`. A hardware-token or cloud-HSM
certificate (required by newer CAs) needs a different `sign.ps1` (for example Azure Trusted Signing);
the rest of the pipeline does not change. Releases attaching the MSI is P5-4.3.

## Building locally

On Windows with WiX Toolset 3.x (the build uses WixUtilExtension and WixUIExtension) (`candle.exe` and `light.exe` are called directly; `%WIX%` locates them):

```powershell
cd client-rs
./crates/installer/scripts/build-msi.ps1
```

On Linux/Docker only the Rust part can be checked (see the root `README` command); the Windows-only
code is type-checked for `x86_64-pc-windows-gnu` as described in `crates/service/README.md`.
