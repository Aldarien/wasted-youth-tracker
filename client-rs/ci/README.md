# client-rs/ci

PowerShell checks that run the automatable rows of `docs/client-parity.md` on a Windows PC
(normally the `windows-latest` runner of `.github/workflows/windows-checks.yml`).

| File | What |
|---|---|
| `lib.ps1` | result lines (`MI-4 PASS|FAIL|SKIP reason`), mock server control, ACL / DPAPI / msiexec helpers |
| `service-checks.ps1` | SV-1..12, OF-1/2/3/7, and the SKIP list of rows that need a desktop; enrolls into the real `%ProgramData%\WYT` and removes it. Run first |
| `msi-checks.ps1` | MI rows, SV-13/14, HI-1/3; installs, repairs, upgrades and removes the product |
| `merge-results.ps1` | fills the Result column of the checklist from result files |

**Do not run these on a PC you use**: they install and remove the service, create and delete a
local user and delete `%ProgramData%\WYT`. Use a throw-away VM (`docs/windows-test-vm.md`).

```powershell
# from client-rs/, elevated, after building (cargo build --release -p wyt-service -p wyt-helper -p wyt-installer -p wyt-mockserver)
# and ./crates/installer/scripts/build-msi.ps1 for the MSI; for the upgrade rows build two newer MSIs with
#   ./crates/installer/scripts/build-msi.ps1 -InstallVersion 0.1.1 -Output target\wix-test\wasted-youth-tracker-0.1.1.msi   (and 0.1.2)
$env:WYT_MOCK_EXE = "$PWD\target\release\wyt-mockserver.exe"
./ci/service-checks.ps1 -Service target\release\wyt-service.exe
./ci/msi-checks.ps1 -Msi target\wix\wasted-youth-tracker.msi -Newer1 target\wix-test\wasted-youth-tracker-0.1.1.msi -Newer2 target\wix-test\wasted-youth-tracker-0.1.2.msi
./ci/merge-results.ps1 -Results ci-results\results.txt -Label "local run" -WhatIf
```

Results go to `ci-results\results.txt` (`$env:WYT_RESULTS` overrides). Rules for a row: it throws to
fail, `throw "SKIP: reason"` to skip, `throw "PARTIAL: what is left"` when only part of the row could be
automated (reported as `SKIP partial: ...`, never as a sign-off), and may output `NOTE: text`.

A FAIL line carries its own evidence: ACL rows print the whole DACL, install rows a digest of the
msiexec log, and the secret rows (MI-6, MI-11, MI-15, MI-16) name file, line number and kind of line
(`PROPERTY CHANGE`, `CustomActionData`, `Property(S)`, ...) with the secret replaced by `<SECRET>`.
Every such hit is also written to `ci-results\secret-hits.txt`; the raw msiexec logs are in
`ci-results\msi-logs\` (they hold only throw-away test tokens of the mock server).
