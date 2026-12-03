# Installing the Windows client (for parents)

The client is a small program that runs in the background on your child's Windows PC, reports
which programs and websites are used and closes them when time is up. It is installed once, by
you, on each PC, and every PC is tied to your server with a one-time token. You do not need a
command line: the installer is a normal setup wizard.

> Status: the installer (`wasted-youth-tracker.msi`) has not been run on a real PC yet. Try it
> on one PC first. If a screen looks different from this page, tell the person who maintains the
> server (they have the checklist in `docs/client-parity.md`, section 7).

## What you need

* The PC runs 64-bit Windows 10 or 11, and you have an administrator account on it.
* The installer file `wasted-youth-tracker.msi` from your server administrator. It should be
  signed: right-click the file, **Properties**, **Digital Signatures** tab. If there is no
  signature or it is not valid, only install it if you built or received it from someone you
  trust directly (see "Signing the installer" below).
* **Where to get the file.** If the server administrator has set it up, the dashboard's devices
  tab has a **Windows client** card with a download link and the file's SHA-256 (check it with
  `Get-FileHash` in PowerShell). The installer is currently **unsigned**: Windows shows an
  "unknown publisher" warning, which is expected for this build.
* The dashboard open in a browser (on any device), logged in as a parent. You will copy two
  things from it: the **server address** and a one-time **enrollment token**.

## Install, step by step

**1. Get the two values.** In the dashboard open your child's devices and press **Add device**.
The page that opens shows the **enrollment token** (shown only once, valid for 24 hours, works
once) and below it the **server address** in its own box. Keep this page open; on the child's PC
you will paste both. (Tip: open the dashboard on the child's PC itself, then copy and paste
between two browser tabs and the installer.)

**2. Start the installer.** On the child's PC double-click the setup file
`wasted-youth-tracker-X.Y.Z-setup.exe` (the card on the devices tab offers it). Windows asks "Do
you want to allow this app to make changes?" (**Yes**). With a standard (non-administrator)
account Windows asks for an administrator's password instead; if you cancel nothing is installed.

If you only have the plain `wasted-youth-tracker-X.Y.Z.msi`, double-clicking it is **not enough**
(you will see *"must be installed by a Windows administrator"* and nothing is installed): open
PowerShell as administrator (Start, type `powershell`, right-click it, **Run as administrator**)
and run `msiexec /i "C:\path\to\wasted-youth-tracker-X.Y.Z.msi"`.

**3. Welcome page.** Press **Next**.

**4. "Connect this PC to your server".** Two boxes:

* *Server address*: paste the address from the "Add device" page, for example
  `https://wyt.example.org`.
* *Enrollment token*: paste the token.

Press **Next**. The installer now checks, **before installing anything**, that:

| If you see ... | It means | What to do |
|---|---|---|
| "Please enter the server address ..." | The first box is empty. | Paste the address. |
| "The server address must start with https:// ..." | A part is missing or the address has spaces. | Copy it again from the page. |
| "That looks like the server address, not the token" | The address was pasted in the token box. | Paste the long code instead. |
| "The token must not contain spaces ..." / "does not look like a complete enrollment token" | Part of the token was copied, or extra words. | Copy exactly the token (the copy button, or select all of it). |
| "This PC cannot reach the server ..." | No internet, wrong address, or a PC clock so wrong that `https` fails. | Open the address in the browser on this PC. If it does not open there either, fix the connection or the date and time. |
| "The address answered, but it does not look like a Wasted Youth Tracker server" | The address is of another website (a path such as `/wyt` may be missing). | Use the address exactly as shown on the "Add device" page. |

The pop-up has an **OK** button and you stay on the page to fix the value. The installer cannot
tell you now whether the token is still valid: it works only once, so checking it would use it up.
That is decided right after you press Install (steps 5 and 6).

**5. Ready to install.** Press **Install**.

**6. Installing and connecting.** First the installer uses the token to connect the PC to your
server (a few seconds, before the progress bar moves), then it copies the files. If the server
refuses the token, a message tells you why in plain words and **nothing stays installed**; if a
later step fails, the connection is undone again too:

| Message | Meaning | What to do |
|---|---|---|
| "This enrollment token is wrong or was already used" | Tokens work once. | Press **Add device** in the dashboard again for a new token, run the installer again. |
| "This enrollment token has expired" | Tokens last 24 hours. | Same: get a new token. |
| "The date or time of this PC is wrong" | The server refuses a PC whose clock is off by more than a few minutes. | Windows Settings, *Time & language*: turn on *Set time automatically*, pick the right time zone, run the installer again. |
| "This PC cannot reach the server" | The connection dropped after the check. | Check the connection and run the installer again. The token is still valid unless the server said otherwise. |
| "The server asked to slow down" | Too many attempts in a short time. | Wait a minute and try again. |

After the message Windows may add a second page saying the setup "ended prematurely": that is
expected, nothing was installed. For a technical person the message ends with a "Technical
detail" line that is safe to share (it never contains the token).

**7. Final page.** It says what to do next and offers **Open the dashboard in my web browser**
(ticked by default). Press **Finish**. Then, in the dashboard:

1. The PC appears under Devices within about a minute and shows "last seen".
2. Each Windows account on that PC shows up on the home page under **Unassigned accounts** the
   first time someone logs on with it. For **each account** choose *This is <child>*, or
   *Parent / untracked* for your own account. Until you decide, the account only gets a short
   daily allowance (see "Several PCs, shared PCs" below).

The protection starts at once and after every restart, even when nobody is logged in. Windows may
show a SmartScreen/Defender message the first time for an unsigned or newly released file: a
**signed** file with the publisher shown is expected; an unknown publisher is not.

### Installing without windows (administrators)

The same two values can be given on the command line; the wizard is then skipped:

```powershell
msiexec /i C:\Users\You\Downloads\wasted-youth-tracker.msi /qn SERVER=https://wyt.example.org ENROLL_TOKEN=PASTE-TOKEN-HERE
```

The "Add device" page shows this line ready to copy under *Installing without windows*. With
`/qn` nothing is displayed; add `/l*v install.log` to get a log (the token is masked in it) and
read the "Technical detail" line. Failures return exit code 1603 (a rolled back install). The
token is only used by the installer and is not written to any file or log. Because it is typed
on a command line, clear the history afterwards (`Clear-History`; close the window).

## Several PCs, shared PCs

Repeat the steps on each PC with a **new token each time**. Which Windows account belongs to
which child is set in the web interface, not on the PC.

**Every Windows account on a PC is watched at the same time**, also when two children are logged
on together (fast user switching, remote desktop). Each account has its own limits: time one child
uses never counts for the other, and a message about a child's time only appears on that child's
screen. An account whose user switched away stays watched while programs keep running in it.

**A new account asks you first.** The first time someone logs on with a Windows account the PC has
not seen, it appears on the web interface's home page under **Unassigned accounts**. Choose
*This is <child>* to count its time for that child, or *Parent / untracked* for your own account
(it is never recorded or closed). Until you decide, the account may use a short daily allowance
(30 minutes by default, set with `unassigned_daily_minutes` in the settings, 0 means no time at
all) and nothing is recorded; when it is used up, its windows are closed like any other limit. Your
decision applies within about five minutes. (If you added the PC with a child selected, the first account
that reports is assigned to that child automatically; later accounts ask.)

If two children share one Windows account, they cannot be told apart: give each child their own
account. To count two accounts for the same child, assign both to that child.

## Signing the installer

Signing is optional for a family install. CI builds the MSI either way, and labels it
`UNSIGNED` when no certificate is configured (`.github/workflows/client-msi.yml`).

**Option 1: do not sign.** An unsigned MSI only shows the SmartScreen "unknown publisher"
warning when it was downloaded through a browser. Copied by USB stick or network share it
normally installs without one. Run it as an administrator.

**Option 2: sign with your own certificate (free).** Create it once, on any PC:

```powershell
$c = New-SelfSignedCertificate -Type CodeSigningCert -Subject "CN=Wasted Youth Tracker" `
     -CertStoreLocation Cert:\CurrentUser\My -NotAfter (Get-Date).AddYears(5)
$pw = Read-Host -AsSecureString "pfx password"
Export-PfxCertificate -Cert $c -FilePath wyt-sign.pfx -Password $pw
Export-Certificate -Cert $c -FilePath wyt-sign.cer
[Convert]::ToBase64String([IO.File]::ReadAllBytes("wyt-sign.pfx")) | Set-Clipboard
```

1. In GitHub, **Settings, Secrets and variables, Actions**, add two repository secrets:
   `WINDOWS_SIGN_PFX_BASE64` (the clipboard value) and `WINDOWS_SIGN_PFX_PASSWORD`. The next
   MSI build is signed and labelled `signed`.
2. On each PC, as an administrator, trust the certificate (the `.cer` file is public and safe
   to copy):
   ```powershell
   certutil -addstore TrustedPublisher wyt-sign.cer
   certutil -addstore Root wyt-sign.cer
   ```
   Do this before installing the MSI. The **Digital Signatures** tab then shows a valid
   signature from "Wasted Youth Tracker".
3. Keep `wyt-sign.pfx` and its password private (delete the clipboard content). Anyone who
   has them can sign software that your PCs will trust. Never put them in the repository.

Trusting the certificate in the `Root` store means Windows accepts anything signed by it, so
use it only on PCs you manage, and remove it (`certutil -delstore Root "Wasted Youth Tracker"`)
if the `.pfx` is ever lost.

**Option 3: a certificate from a certificate authority.** Needed only if you hand the
installer to other families. Certificate authorities now keep the private key on a hardware
token or cloud HSM, so you cannot export a `.pfx` and the secrets above do not apply: use the
provider's cloud signing service (for example Azure Artifact Signing, or SignPath Foundation
for public open-source repositories) in the workflow instead.

## Update

### From the dashboard (clients 0.1.16 and later)

When the server has a newer installer than a PC runs, the devices page shows **Update to X.Y.Z**
next to that PC. Press it. The next time the PC reports (someone has to be signed in), it
downloads the installer from your server, checks it, and installs it silently. It keeps its
identity. Until then the page says the update is approved; when it is done the version column
shows the new number. Each later release needs its own approval.

* The server needs the MSI in its download folder (`CLIENT_MSI_DIR`).
* The PC must reach the server over **https**. Over plain http it never updates itself.
* The installer is not signed with a release key: whoever controls your server controls what the
  PCs install. Keep the server and the parent accounts safe.
* A failed install is tried again after 6 hours, three times in all. The reason is in
  `%ProgramData%\WYT\wyt-service.log` and `%ProgramData%\WYT\update\install.log`
  (an administrator can read them).

Clients older than 0.1.16 cannot do this: update each of them by hand once, as below.

### By hand

Double-click the newer `wasted-youth-tracker-X.Y.Z-setup.exe` and accept the Windows prompt for
administrator rights. It asks nothing (the PC already knows your server) and keeps its identity: no
new token is needed and it stays in the web interface as the same device.
Do not double-click the `.msi` itself: Windows does not give it administrator rights.
Silent, from an administrator PowerShell: `msiexec /i wasted-youth-tracker-X.Y.Z.msi /qn`.
Update the server first, then the PCs.

## Remove it (parents only)

The client cannot be uninstalled without you, even by someone with an administrator account.

**1. Get the code.** In the dashboard open the devices page, find the PC and press **Uninstall
code**. A short code appears once (for example `K7QM2-9XWPD`). It works once and expires after 30
minutes. Pressing the button again replaces the old code.

**2. Start the removal on the PC**, any of these ways:

* **Windows Settings**: *Apps*, *Installed apps*, **Wasted Youth Tracker**, *Uninstall*.
* Double-click the installed `.msi` again and choose **Remove**.
* Silent: `msiexec /x C:\Users\You\Downloads\wasted-youth-tracker.msi /qn UNINSTALL_CODE=K7QM2-9XWPD`.
  (Use the same `.msi` version that is installed.)

**3. "Only a parent can remove this program".** The installer window asks for the uninstall
code and explains where to get it (what you did in step 1). Type or paste the code and press
**Next**, then **Remove**. The case and the dash do not matter.

If something is wrong nothing is removed and the protection keeps running:

| Message | What to do |
|---|---|
| "Please enter the uninstall code ..." / "does not look like an uninstall code" | Copy the code again from the devices page. |
| "The uninstall code is wrong or was already used" | Press **Uninstall code** again for a new one. Five wrong tries cancel a code. |
| "The uninstall code has expired" | Same: get a new code (they last 30 minutes). |
| "This PC cannot reach the server" | See below. |
| "The date or time of this PC is wrong" | Fix the clock in Windows Settings and try again. |
| "The server no longer accepts this PC" | The device was revoked or deleted in the dashboard. Ask whoever runs the server. |
| "Only a parent can remove Wasted Youth Tracker" (silent run) | You ran `/x` without `UNINSTALL_CODE`. |

The final page says the program was removed. In the dashboard the device now shows as
"uninstalled"; you can delete it there.

**If the PC is offline.** The code is checked by the server, so the PC must reach it. Connect the
PC to any network that can reach the server (a phone hotspot is fine) and try again; the same code
still works if its 30 minutes have not passed. There is no code that works without the server on
purpose: it could be used by anybody. If the server no longer exists, ask whoever ran it for help
removing the service by hand.

## Problems

| Symptom | What to do |
|---|---|
| Install fails with a message about the token | Used or expired. Press **Add device** for a new one. |
| "This PC cannot reach the server" | Open the server address in a browser on that PC; check the date and time of the PC (certificates). |
| The setup ends with only "ended prematurely" | Run it again and read the message shown before it, or give your administrator the log: `msiexec /i wasted-youth-tracker.msi /l*v install.log`. |
| Device does not appear | Wait two minutes; check the PC has internet; ask the administrator to look at `C:\ProgramData\WYT\wyt-service.log` (readable by administrators only). |
| Removal asks for a code but you have none | Devices page, **Uninstall code**. Only parents can see it. |

## Websites are not recognised in the browser

Blocking by website needs the client to read the address bar of the browser. If the console shows
programs but never a site, run this on the child's PC (in the folder of the program, usually
`C:\Program Files\Wasted Youth Tracker`) while the browser has a normal page open:

```
wyt-helper.exe --probe-address
```

Click the browser window within five seconds. It prints every text field and combo box Windows reports for that
window, with its name, id and value, and marks the one taken as the address bar. If none is marked,
send those lines to the developer: they show how that browser (or its language) names the field.

## The site filter (blocked sites never load)

While the service runs it also runs a small web proxy on the PC (`127.0.0.1:17180`, reachable only
from that PC) and tells the browsers to use it. A blocked site is refused before the page is
fetched, so it never loads; the browser shows its own "proxy refused the connection" page (plain
http sites show "This site is blocked"). Which rules apply is decided by the Windows account that
runs the browser, so a parent signed in on the same PC is not filtered.

Nothing has to be set up after the installation: the service writes the settings itself, and
writes them again every minute (a browser update or a newly installed browser is covered within a
minute). The settings are:

* **Chrome, Edge, Brave, Chromium**: machine policies under
  `HKLM\SOFTWARE\Policies\<browser>` (`ProxyMode`, `ProxyServer`, DNS over HTTPS off). The browser
  shows "managed by your organization" and the child cannot change the proxy.
* **Firefox, LibreWolf, Waterfox and similar**: a `distribution\policies.json` in the browser's
  install folder (proxy locked, DNS over HTTPS off). Other entries in that file are kept.

Limits to know about:

* Only browsers that follow those settings are filtered. A browser that is not known, or one run
  from a folder the child owns, is still caught by the slower address-bar check (a few seconds
  after the page started loading).
* Paths (`youtube.com/shorts`) can only be matched for plain http; for https the proxy sees the
  host only, so the address-bar check still handles path rules.
* A child with an administrator account can undo the settings. The child account should be a
  standard one.
* If the service stops normally the settings are removed again, so the PC is never left pointing
  at a proxy that is not there. If it is killed they stay (safe side: no unfiltered browsing). To
  take them away by hand, as administrator: `wyt-service.exe remove-filter`.
* Debug mode (`disable-enforcement`) lets everything through the proxy.
