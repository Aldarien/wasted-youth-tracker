# Installer: manual checks on a real Windows PC

Nothing about the MSI could be built or run in Docker/Linux: the WiX source, `cargo-wix`, the
custom action DLL inside `msiexec`, the service registration, ACLs, signing and the upgrade path
are all unverified. Use a clean Windows 10/11 VM with a snapshot, a dev server with a parent
account and the server follow-up P3-12.6 (uninstall code endpoints) for rows MI-14 and up.
Record pass/fail and the Windows version per row.

Build first: `cd client-rs; ./crates/installer/scripts/build-msi.ps1` (or take the artifact of
`.github/workflows/client-msi.yml`; note whether CI itself succeeded, including `cargo wix` and
the `-C -dBin=...` / `-ext WixUtilExtension` arguments).

| # | Area | Steps | Expected |
|---|---|---|---|
| MI-1 | Build (CI) | Run the workflow on `windows-latest` | Green; artifact `wasted-youth-tracker-msi-...`; if `cargo wix` rejects the arguments, fix `build-msi.ps1` (then candle/light directly) |
| MI-2 | Install, no token | `msiexec /i x.msi /l*v i.log` on a clean PC | Installs; files in `C:\Program Files\Wasted Youth Tracker\`; service `WytService` exists, LocalSystem, start type Automatic, **not running** (no enrollment) and the install did not fail with error 1920 |
| MI-3 | Install + enroll | `msiexec /i x.msi /l*v i.log SERVER=http://<dev> ENROLL_TOKEN=<token>` | Install succeeds; `C:\ProgramData\WYT\service.toml` has `device_id`; `device.key` is a DPAPI blob; the service is Running; the server lists the device and `/v1/config` calls arrive signed |
| MI-4 | Enroll failure | Same with a used token, then with a wrong `SERVER`, then without `SERVER` | Install fails (1603) with a readable reason, rolled back: no service, no files in Program Files; no `device.key` written for a rejected token |
| MI-5 | ACLs | `icacls C:\ProgramData\WYT` and on `device.key`; try to read as a standard user | Only SYSTEM and Administrators, inheritance off; standard user denied; the same after the service restarted |
| MI-6 | Token never logged | After MI-3 run `findstr /s /i "<token>" i.log C:\ProgramData\WYT\* C:\Windows\Temp\*.log %TEMP%\*.log`; also open `i.log` and read the `WytEnroll` lines | Token appears nowhere; `ENROLL_TOKEN`, `UNINSTALL_CODE` and the action data show `(*******)` |
| MI-7 | Autostart | Reboot without logging in; then `sc query WytService` | Running without a user session; service log shows the start; helper appears after logon |
| MI-8 | Failure recovery | Kill `wyt-service.exe` in Task Manager | Service restarts after ~30 s |
| MI-9 | Service start condition | Install with a token, uninstall (with code), install again without a token on a PC that still has `service.toml` | Second install starts the service (the `WYT_ENROLLED` search worked) |
| MI-10 | Upgrade keeps identity | Install v0.1.0 with a token; note `device_id` and a hash of `device.key`; build the same MSI with `version` bumped to 0.1.1; `msiexec /i new.msi /qn` | Upgrades in place; same device id and key hash; the server shows one device (not two); service Running; old files replaced |
| MI-11 | Upgrade with token by mistake | Upgrade with `ENROLL_TOKEN=<fresh>` | Succeeds, token **not** consumed (check in the UI), key unchanged |
| MI-12 | Downgrade | Install 0.1.1, then the 0.1.0 MSI | Refused with the downgrade message |
| MI-13 | Upgrade during use | Upgrade while a helper dialog is open | Helper and service replaced without a reboot request; if a reboot is requested, record it |
| MI-14 | Uninstall without code | `msiexec /x x.msi /qn` and also Apps & features | Fails; the "Only a parent can remove ..." text is shown/logged; the service is still installed and Running; nothing removed |
| MI-15 | Uninstall with a valid code | Parent UI issues a code; `msiexec /x x.msi UNINSTALL_CODE=<code>` | Succeeds; service, files and `device.key`/`service.toml` gone; the server shows the device revoked/uninstalled; the code cannot be reused |
| MI-16 | Uninstall with a wrong/expired code | Wrong code, then expire one | Fails, rolled back, device still working |
| MI-17 | Uninstall offline | Disconnect the network, valid code | Fails with "needs the server" (no bypass); works after reconnecting with a **new** code if the old one expired |
| MI-18 | Uninstall of an unenrolled PC | Install with no token, uninstall without a code | Succeeds |
| MI-19 | Standard user | Run the MSI from a standard account | UAC asks for admin credentials (per-machine install); cancelled = nothing installed |
| MI-20 | Signing | Right-click the MSI, `exe`s and DLL: Digital Signatures; `signtool verify /pa` | Valid, timestamped; unsigned build is labelled UNSIGNED and SmartScreen warns as expected |
| MI-21 | Windows Defender / SmartScreen | Install the signed MSI on a fresh VM with Defender on | Note any detection of the service or DLL (a custom action DLL that calls the network is a classic false positive) |
| MI-22 | Repair | `msiexec /fa x.msi` | Files restored; enrollment, key and device id unchanged |
| MI-23 | Install path with a space and 32-bit shell | Run from a 32-bit cmd | Installs in `Program Files` (64-bit), not `Program Files (x86)` |
| MI-24 | Missing data dir | Delete `C:\ProgramData\WYT` then repair | Recreated with the right ACL |

Open points to decide after the first run: whether `util:PermissionEx` really removes inherited
rights on the folder (MI-5), whether the `WYT_ENROLLED` `DirectorySearch` with `[%ProgramData]`
works at AppSearch time (MI-9; fallback: registry marker written by the enroll action), and whether
a GUI prompt for the uninstall code is wanted for parents (today: command line only).
