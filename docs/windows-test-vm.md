# Manual Windows pass on a Hyper-V VM

How to run the rows of [client-parity.md](client-parity.md) that the hosted CI runner cannot show
(see "Automated checks" there for which those are). The recipe is written for a Windows 11 Pro
host with Hyper-V. The server is either one on your network (for example a Podman host behind Traefik) or a Docker dev server on the same PC; each step says which.

> **Status:** written without a Hyper-V host at hand and **not run end to end**. The commands are
> standard Hyper-V/Windows ones, but expect to adjust names (switch, VM, IP addresses) and tell
> us what you had to change.

What each environment can show:

| Environment | Good for | Cannot show |
|---|---|---|
| CI runner (`windows-checks.yml`) | MSI install/repair/upgrade/downgrade/uninstall, service settings, ACLs, DPAPI, enrollment, signed requests, token greps, queue/cache protection | a desktop, a second logon session, reboot, standby, real windows to close |
| Hyper-V VM (this document) | everything except the items below | real sleep/hibernate, real audio hardware, Windows with truly simultaneous console and RDP sessions (see the limits) |
| Windows Sandbox (end of this document) | quick throw-away runs of sections 1, 2, 5, and the install rows of 7 | users, fast user switching, RDP, checkpoints, a persistent service across restarts |

Other hypervisors (VirtualBox 7, VMware Workstation Pro) work for the same rows (users, snapshots,
RDP), but on a PC where Hyper-V or WSL2 is on (Docker Desktop turns it on) they run in a slower
compatibility mode and bring nothing the checklist needs, so Hyper-V is the recommended choice.
Everything in Hyper-V can also be done in its Manager (Action, New, Virtual Machine; right-click,
Checkpoint) instead of PowerShell.

## 1. Prepare the host

1. Hyper-V on (Windows 11 Pro/Enterprise/Education). In an elevated PowerShell:

   ```powershell
   Get-WindowsOptionalFeature -Online -FeatureName Microsoft-Hyper-V-All | Select-Object State
   Enable-WindowsOptionalFeature -Online -FeatureName Microsoft-Hyper-V-All   # reboot afterwards
   ```

2. Download the **Windows 11 Enterprise evaluation** ISO from the Microsoft Evaluation Center
   (90 days; rearm or rebuild the VM when it expires). The Hyper-V "Quick Create" gallery image
   also works but is large and has developer tools you do not want on the test PC.
3. A virtual switch for the VM. Create the switch **before** the VM and pass its name to
   `New-VM -SwitchName` in step 2 (a VM must exist before `Connect-VMNetworkAdapter` can move
   it to another switch). Pick one:

   **A. The server is on your network (Podman host, Traefik, a name such as `wyt.vm.internal`):
   the built-in *Default Switch*, nothing to create.** Hyper-V makes it itself. The VM gets
   internet through NAT, reaches any server on your LAN, and its DNS is forwarded from this PC, so
   a name your DNS (AdGuard) knows resolves in the VM. The address of the VM changes after a
   reboot of this PC, which does not matter because nothing connects *to* the VM. Use
   `-SwitchName "Default Switch"` in step 2, or pick it in the wizard of Hyper-V Manager (Action,
   New, Virtual Machine). The VM must also trust your local CA (section 4, "A server on your
   network"). If you need the VM to appear on the LAN with its own address (for example to
   reach it from another PC), create an External switch instead and use it the same way:

   ```powershell
   New-VMSwitch -Name wyt-ext -NetAdapterName "Ethernet" -AllowManagementOS $true   # name from Get-NetAdapter
   ```

   **B. A dev server on this PC (Docker Desktop): a private Internal switch,** so the dev server
   is not reachable from outside and the host address never changes (the *Default Switch* gets
   a new address after every host reboot):

   ```powershell
   New-VMSwitch -Name wyt-lab -SwitchType Internal
   New-NetIPAddress -InterfaceAlias "vEthernet (wyt-lab)" -IPAddress 192.168.77.1 -PrefixLength 24
   ```

   Then in step 2 use `-SwitchName wyt-lab`. No internet in this switch: that is fine for the
   checklist, but Windows Update and the evaluation activation need a second adapter on the
   *Default Switch* while you prepare the base image (add it, update, then remove it again, rows
   SV-12 and MI-29 want a controlled network anyway).

   To remove a switch you no longer need (no VM may use it):
   `Get-VMNetworkAdapter -VMName * | Where-Object SwitchName -eq 'wyt-lab'` lists the users, then
   `Remove-VMSwitch -Name wyt-lab -Force`. For an Internal switch also check
   `Get-NetAdapter | Where-Object Name -like '*wyt-lab*'`; if the adapter or its address is left,
   `Remove-NetIPAddress -InterfaceAlias "vEthernet (wyt-lab)" -Confirm:$false` and remove the
   switch again.

## 2. Create the VM

```powershell
$vm = "wyt-test"
$switch = "Default Switch"   # the switch from step 1.3: "Default Switch" (server on your network), wyt-ext (External) or wyt-lab (dev server here)
New-VM -Name $vm -Generation 2 -MemoryStartupBytes 4GB -NewVHDPath "D:\VMs\$vm.vhdx" -NewVHDSizeBytes 64GB -SwitchName $switch
Set-VMProcessor $vm -Count 2
Set-VMMemory $vm -DynamicMemoryEnabled $false
Set-VMFirmware $vm -EnableSecureBoot On
Set-VMKeyProtector $vm -NewLocalKeyProtector ; Enable-VMTPM $vm      # Windows 11 wants a TPM
Add-VMDvdDrive $vm -Path "D:\ISO\Win11_Enterprise_Eval.iso"
Set-VMFirmware $vm -FirstBootDevice (Get-VMDvdDrive $vm)
Enable-VMIntegrationService $vm -Name "Guest Service Interface"        # for Copy-VMFile
Start-VM $vm ; vmconnect.exe localhost $vm
```

Install Windows 11 (press a key to boot from the DVD quickly). Use a **local** account, not a
Microsoft account: in the first setup screen press Shift+F10 and run `oobe\bypassnro`, then
choose "I don't have internet". Name the first account `wytadmin` (an administrator, this is the
parent/admin account of the rows).

Give the VM a fixed address in the lab network (elevated PowerShell inside the VM; check the
alias with `Get-NetAdapter`):

```powershell
New-NetIPAddress -InterfaceAlias "Ethernet" -IPAddress 192.168.77.10 -PrefixLength 24
```

### Two standard users and the admin

Inside the VM, elevated PowerShell. Use throw-away passwords and write them down in your notes:

```powershell
$p = Read-Host "password for the children" -AsSecureString
New-LocalUser child1 -Password $p -FullName "Child One" -PasswordNeverExpires
New-LocalUser child2 -Password $p -FullName "Child Two" -PasswordNeverExpires
Add-LocalGroupMember -Group Users -Member child1, child2      # standard users, not administrators
Get-LocalGroupMember -Group Administrators                    # must list only wytadmin (and Administrator)
```

Log on once as each of them (this creates the profile and the SID the first report carries), then
log off. Map them in the dev server's parent UI (`child1` to the first child, `child2` to the
second; keep `wytadmin` "parent / untracked") as the header of section 4 asks.

### RDP and fast user switching

```powershell
Set-ItemProperty 'HKLM:\System\CurrentControlSet\Control\Terminal Server' -Name fDenyTSConnections -Value 0
Enable-NetFirewallRule -DisplayGroup "Remote Desktop"
Add-LocalGroupMember -Group "Remote Desktop Users" -Member child1, child2
# Let one account have more than one session (HI-19, "RDP and console, same user"):
Set-ItemProperty 'HKLM:\System\CurrentControlSet\Control\Terminal Server' -Name fSingleSessionPerUser -Value 0
```

* Fast user switching is on by default on a PC that is not joined to a domain: Win+L, then
  "Switch user", or Start, account picture, the other account.
* Connect over RDP from the host with `mstsc /v:192.168.77.10`, or use the console window of
  `vmconnect`. In `vmconnect` turn on **Enhanced session** (View menu) for clipboard, audio and
  drive redirection.

## 3. Checkpoints

Use **Standard** checkpoints (VM settings, Checkpoints) so the memory and the running service are
restored exactly; "Production" checkpoints do not restore running programs.

```powershell
Set-VM wyt-test -CheckpointType Standard
Checkpoint-VM wyt-test -SnapshotName "00-clean-updated"
```

| When | Checkpoint name | Why |
|---|---|---|
| After Windows Update, users, RDP, before any WYT file is copied | `00-clean-updated` | the clean PC for section 7 and for re-runs of everything |
| Sections 1-2 done, binaries in `C:\wyt\` | `10-binaries` | start of section 3 and 4 (`sc create` by hand) |
| Before section 3 | `30-before-service` | |
| Before section 4 (service installed, helper next to it, children mapped) | `40-before-helper` | HI rows leave sessions and processes behind |
| Before section 5 and 6 | `50-before-ui`, `60-before-offline` | |
| Before section 7 | `70-before-msi` (equal to `00` if you install nothing else) | installer rows are destructive |

Restore between destructive rows (`Restore-VMCheckpoint -VMName wyt-test -Name <name> -Confirm:$false`):
MI-15, MI-24 and the whole upgrade chain (MI-9 to MI-13), HI-3 (squatting), HI-8 (killing the helper
six times), HI-20/HI-21 (a new local account is remembered by the server, so also delete the device
or account in the parent UI), OF-7 (corrupt files), SV-9 (clock). After a restore the clock jumps
back, which the next rows must not mistake for a failure. For SV-9 turn the host time
synchronisation off first, or Hyper-V will undo your clock change:

```powershell
Disable-VMIntegrationService wyt-test -Name "Time Synchronization"
# ... SV-9 ... then
Enable-VMIntegrationService wyt-test -Name "Time Synchronization"
```

## 4. Reach the server from the VM

### A server on your network (Podman host behind Traefik)

Use this with the Default Switch or an External switch (section 1, option A). The server and its certificate already
exist, so there is nothing to start on this PC.

1. **Name:** the VM must resolve the server's name (for example `wyt.vm.internal`). With the
   External switch it takes DHCP's DNS, normally your AdGuard. Check from the VM:
   `Resolve-DnsName wyt.vm.internal`. With the Default Switch the DNS comes from this PC. If it fails, set the DNS server on the VM's adapter by hand
   or add a line to `C:\Windows\System32\drivers\etc\hosts`.
2. **Trust your local CA inside the VM** (step-ca root certificate), as an administrator:
   `Import-Certificate -FilePath root_ca.crt -CertStoreLocation Cert:\LocalMachine\Root`. Without it the
   client refuses the HTTPS connection (SV-11 untrusted: remove it again and check the log shows the
   TLS error, SV-11 trusted: import it). A browser in the VM must show `https://wyt.vm.internal/health`
   as `status: ok`.
3. **Test data:** in the parent UI (`AUTH_MODE=session`) create a test child such as `vmtest`, the
   mappings and one enrollment token per install, so the rows do not mix with real data. Revoke the
   test devices afterwards. Do not put basic auth in front of `/v1/*` in Traefik: the client signs
   its requests and sends no basic-auth credentials.
4. Use `https://wyt.vm.internal` as `SERVER=` and `--server`. You can get the MSI from the app's own
   download card (`deploy/quadlet/README.md`, "Offering the Windows client"), which tests that page too.

### A dev server on this PC (Docker Desktop, Internal switch)

1. Start the server so that it listens on all host interfaces. The compose file maps
   `"${UI_PORT:-8081}:80"`, which Docker Desktop binds on every interface; keep it that way (a
   mapping like `127.0.0.1:8081:80` is not reachable from the VM).

   ```powershell
   docker compose --profile ui up -d --build ; docker compose run --rm php php bin/migrate.php
   ```

2. Open the port for the lab switch only. Windows treats a new internal switch as a "Public"
   network, so add a rule for that interface:

   ```powershell
   New-NetFirewallRule -DisplayName "WYT dev server (lab)" -Direction Inbound -Protocol TCP -LocalPort 8081 `
     -InterfaceAlias "vEthernet (wyt-lab)" -Action Allow
   ```

3. From the VM: `Invoke-RestMethod http://192.168.77.1:8081/health` must return `status: ok`. That
   address is what you pass as `SERVER=` and `--server`.
4. In the parent UI create the parent, two children, the mappings and one enrollment token per
   install (see the header of sections 2-4 in the checklist).

### TLS (rows SV-11, MI-29, MI-30)

* **Plain HTTP on the lab switch (default).** Nothing to do; SV-11 is then not exercised.
* **HTTPS with a private CA** ([tls-lan.md](tls-lan.md)): run the reverse proxy with `tls internal`
  on the host, listening on 443 of `192.168.77.1`, name it `wyt.home.arpa` and add
  `192.168.77.1 wyt.home.arpa` to the VM's `C:\Windows\System32\drivers\etc\hosts`. Do **not** put
  basic auth in front of `/v1/*` (the v1 client signs its requests and sends no basic-auth
  credentials; tls-lan.md describes the legacy client). For SV-11 trusted: import the proxy's
  root certificate into the VM (`Import-Certificate -FilePath root.crt -CertStoreLocation Cert:\LocalMachine\Root`);
  untrusted: remove it again (`certmgr`, or delete it from `Cert:\LocalMachine\Root`) and check the
  log shows the TLS error.

### Without the parent UI: the mock server

Rows that only need a server that answers (sections 2 and 3 without the dashboard, MI-2 to MI-12)
can run against `wyt-mockserver.exe` (CI artifact `wyt-mockserver`): `wyt-mockserver.exe --bind 0.0.0.0:8099`
on the host or inside the VM. Control it as the CI scripts do (`client-rs/ci/lib.ps1`:
`/_mock/token`, `/_mock/uninstall-code`, `/_mock/net`, `/_mock/clock`, `/_mock/state`). It has no
dashboard, one fake child and no real limits, so rows that look at the parent UI (SV-6 listing,
SV-10, MI-31, HI-20, HI-21) still need the real server.

## 5. Where to put the binaries and the MSI

Take them from the CI run you want to sign off (artifacts `wasted-youth-tracker-msi-*`,
`wyt-test-packages`, `wyt-mockserver`) and note the run id and the commit in the checklist header.

```powershell
gh run download <run-id> -n wasted-youth-tracker-msi-UNSIGNED -D D:\wyt-drop
gh run download <run-id> -n wyt-test-packages -D D:\wyt-drop
Get-ChildItem D:\wyt-drop -Recurse -File | Get-FileHash | Format-Table Hash, Path   # keep this list in your notes
Get-ChildItem D:\wyt-drop -Recurse -File | ForEach-Object {
  Copy-VMFile wyt-test -SourcePath $_.FullName -DestinationPath "C:\wyt\$($_.Name)" -FileSource Host -CreateFullPath -Force }
```

`Copy-VMFile` only copies host to VM. Keep everything in `C:\wyt\` (admin-writable only: rows HI-14
and the key rows assume ordinary users cannot replace the binaries; never run the service from a
user's Downloads folder). For section 1-4 the files are `wyt-service.exe`, `wyt-helper.exe` and
the MSI is for section 7. For the 0.1.1 / 0.1.2 MSIs of the upgrade rows use `wix-test\*.msi`
from `wyt-test-packages`.

## 6. Reading what happened

* Service log (as an administrator, in the VM):
  `Get-Content C:\ProgramData\WYT\wyt-service.log -Wait -Tail 40`. It rotates at 1 MiB into
  `.1` to `.3`. The helper writes to its stderr only; to see it run
  `C:\wyt\wyt-helper.exe` yourself from a console in the child's session (HI-9, UI rows).
* Service state: `sc.exe query WytService`, `sc.exe qfailure WytService`,
  `Get-Process wyt-service, wyt-helper -IncludeUserName` (needs an elevated prompt).
* Windows Installer log: `msiexec /i x.msi /l*v C:\wyt\i.log`; token, uninstall code and the
  action data must show `(*******)`.
* Server side: `docker compose logs -f` on the host, and the activity list in the parent UI.
* SV-12 network down: `Disconnect-VMNetworkAdapter wyt-test` and `Connect-VMNetworkAdapter wyt-test -SwitchName wyt-lab`.

## 7. Notes and screenshots per row

* One file per section, `C:\wyt\notes\section-N.md`, one heading per row id. In it: date, Windows
  build (`winver`), what you did, what you saw, `PASS` or `FAIL` and why.
* Screenshots with Win+Shift+S (saved by the Snipping Tool in `Pictures\Screenshots`); name them
  `<row id>-<what>.png`. In `vmconnect` the Ctrl+Alt+Del key is Ctrl+Alt+End.
* Copy files back to the host through Enhanced session drive redirection (the `mstsc`/`vmconnect`
  "Local resources" tab) or an SMB share on the host; `Copy-VMFile` does not work in that direction.
* A result file in the CI format lets the checklist be filled in mechanically:

  ```text
  HI-4 PASS
  HI-7 FAIL the spoofed Hello was logged but the dialog appeared in the other session
  ```

  ```powershell
  ./client-rs/ci/merge-results.ps1 -Results manual-results.txt -Label "manual, Win11 24H2 26100"
  ```

  A result the CI wrote is replaced by the new one; a human entry is never overwritten without `-Force`.

## 8. Limits of the VM

* **Standby and hibernate (SV-22, SV-23, SV-24, OF-9).** A Gen2 VM has no sleep state and no
  `PBT_APMRESUMESUSPEND` event. `Save-VM` / `Restore-VMCheckpoint` jumps the clock instead and so
  exercises only the wall-clock-jump fallback (`2 * interval + 60 s`). Run the power-event rows on
  a physical PC.
* **Two sessions at once (HI-11, HI-16 to HI-19).** Windows 11 does not allow two *active*
  interactive sessions: when child B connects over RDP while A is on the console, A's console
  session is disconnected (still logged on, programs still running). That is the "Disconnected
  session" case and is what the rows really test, but "both on screen at the same time" needs
  Windows Server with the RDS role (or an unsupported RDP wrapper).
* **Audio (UI-1, UI-3, UI-10, UI-11).** There is no sound card; with Enhanced session the beeps
  come through RDP audio redirection, which is a different path from a real speaker. Judge
  durations and tones on a physical PC.
* **DPI (UI-9).** Set 125 % and 150 % scaling in the VM's display settings and reconnect; real
  monitors may differ.
* **Defender, SmartScreen, signing (MI-20, MI-21).** Meaningful on the VM only with the signed MSI
  and an up to date Defender; the CI MSI is unsigned.
* **Time.** Restoring a checkpoint moves the clock; see the time-synchronisation note above.
* **DPAPI "does not decrypt elsewhere" (SV-4).** Copy `device.key` to a second VM (clone the base
  checkpoint) and try `[Security.Cryptography.ProtectedData]::Unprotect(...)` with `LocalMachine`
  there.

## 9. Windows Sandbox variant

For a quick, throw-away run of sections 1, 2, 5 and the install and removal rows without building
a VM. Needs Windows 11 Pro/Enterprise (not Home):

```powershell
Enable-WindowsOptionalFeature -Online -FeatureName "Containers-DisposableClientVM" -All   # reboot
```

Save as `wyt.wsb` and double-click it (adjust the host folders; the folder with the binaries is
mapped read-only):

```xml
<Configuration>
  <Networking>Enable</Networking>
  <MappedFolders>
    <MappedFolder><HostFolder>D:\wyt-drop</HostFolder><SandboxFolder>C:\wyt</SandboxFolder><ReadOnly>true</ReadOnly></MappedFolder>
    <MappedFolder><HostFolder>D:\wyt-notes</HostFolder><SandboxFolder>C:\notes</SandboxFolder><ReadOnly>false</ReadOnly></MappedFolder>
  </MappedFolders>
  <LogonCommand><Command>powershell.exe -NoExit -Command "cd C:\wyt"</Command></LogonCommand>
</Configuration>
```

* The dev server on the host is reachable at the host's address on the sandbox's NAT (not
  `localhost`): in the sandbox `Get-NetRoute -DestinationPrefix 0.0.0.0/0` shows it as the next hop.
  The host firewall rule from section 4 must allow that interface too (it is a different
  adapter than `wyt-lab`).
* You are `WDAGUtilityAccount`, an administrator. You can create more local users with
  `net user`, but there is **no fast user switching, no RDP into the sandbox, no checkpoints and
  no second console**, so sections 4 (HI-10 to HI-22) and the multi-account rows cannot be run.
* The sandbox is deleted when you close it: nothing survives a session, so the "survives a
  reboot" rows (SV-15, MI-7, OF-4) are out. A restart inside the sandbox is allowed on recent
  builds but you must not expect a service to be there afterwards unless it is registered
  again.
* No sleep, no audio hardware worth judging, default 4 GB of memory, one sandbox at a time.
