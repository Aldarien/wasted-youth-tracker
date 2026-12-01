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
| `client-rs/crates/installer/wix/main.wxs` | WiX 3 source (built by `cargo-wix`) |
| `client-rs/crates/installer/src/` | `wyt_installer.dll`: the two MSI custom actions (`WytEnroll`, `WytAuthorizeUninstall`) |
| `client-rs/crates/installer/scripts/build-msi.ps1` | build, sign, `cargo wix`, sign the MSI |
| `client-rs/crates/installer/scripts/sign.ps1` | `signtool` with the CI secret |
| `.github/workflows/client-msi.yml` | builds on `windows-latest`, uploads the MSI |
| `client-rs/crates/service/src/uninstall.rs` | the client half of the uninstall code check |

## What the MSI does (P3-12.1)

* Installs `wyt-service.exe` and `wyt-helper.exe` into `C:\Program Files\Wasted Youth Tracker\`
  (ordinary users cannot write there: the service starts the helper in every session).
* Registers the service `WytService` (LocalSystem, start `auto`, restart after failure, 30 s).
  The service is started at install end only when the PC is enrolled (token given, or
  `%ProgramData%\WYT\service.toml` already exists); an unenrolled service would just exit.
* Creates `%ProgramData%\WYT` with only SYSTEM and Administrators (`util:PermissionEx`). The service
  applies the same protected DACL itself whenever it opens its key store, so a wrong ACL from the
  MSI cannot persist.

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
  (never a command line). `MsiHiddenProperties` lists `ENROLL_TOKEN`, `UNINSTALL_CODE` and the
  names of both actions, so Windows Installer masks them in `msiexec /l*v` logs, including the
  action data. The DLL never writes the token to any log or message, errors never echo the input
  (tests: `errors_never_echo_the_input`, `enroll::tests`), and `EnrollToken` is redacted in `Debug`.
  The manual check MI-6 greps a verbose log for the token.
* Idempotent: when `service.toml` already has a device id (repair, reinstall, upgrade with a token
  by mistake) the action succeeds without calling the server and **never replaces the key**.
* A token on the command line is visible to other processes on the PC while `msiexec` runs and in
  shell history. Parents run the command in an elevated window on the child's PC and should clear
  the history; the token is single use and expires (server side), which limits the damage.
  The one-click bootstrapper (P3-13) removes the problem.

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
* **Limit:** the removal from the Windows UI (Apps & features) cannot ask for the code, so it fails
  with the message "Only a parent can remove ..."; the command line is the way.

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

On Windows with WiX Toolset 3.x and `cargo install cargo-wix --locked`:

```powershell
cd client-rs
./crates/installer/scripts/build-msi.ps1
```

On Linux/Docker only the Rust part can be checked (see the root `README` command); the Windows-only
code is type-checked for `x86_64-pc-windows-gnu` as described in `crates/service/README.md`.
