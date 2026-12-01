# Installing the Windows client (for parents)

The client is a small program that runs in the background on your child's Windows PC, reports
which programs and websites are used and closes them when time is up. It is installed once, by
you, on each PC, and every PC is tied to your server with a one-time token.

> Status: the installer (`wasted-youth-tracker.msi`) has not been tested on a real PC yet. Try
> it on one PC first. If something looks different from this page, tell the person who maintains
> the server.

## What you need

* The PC runs 64-bit Windows 10 or 11, and you have an administrator account on it.
* The address of your server, for example `https://wyt.example.org`. The PC must be able to
  open it in a browser.
* The installer file `wasted-youth-tracker.msi` from your server administrator. It should be
  signed: right-click the file, **Properties**, **Digital Signatures** tab. If there is no
  signature or it is not valid, do not install it.
* A one-time **enrollment token** from the web interface (it expires after a short time and
  works once).

## Install

1. In the web interface, go to your child's devices and press **Add device**. Copy the token.
2. On the child's PC, open **Windows Terminal** or **PowerShell** *as administrator* (right-click,
   *Run as administrator*).
3. Run (replace the server and token, and the path of the file):

   ```powershell
   msiexec /i C:\Users\You\Downloads\wasted-youth-tracker.msi SERVER=https://wyt.example.org ENROLL_TOKEN=PASTE-TOKEN-HERE
   ```

   Add `/qn` to see no windows at all. The token is only used by the installer and is not
   written to any file or log. Because it is typed on a command line, clear the history afterwards
   (`Clear-History`; close the window).
4. Wait for the installer to finish. If it says **"could not enroll this PC"**, read the reason:
   *token already used* or *expired*: make a new token; *server cannot be reached*: check the
   address and the internet connection. Nothing is left behind when the installer fails.
5. In the web interface, the device should appear within a minute and show "last seen".

The protection starts at once and also after every restart, even when nobody is logged in. Windows
may show a SmartScreen/Defender message the first time for an unsigned or newly released file:
a **signed** file with the publisher shown is expected; an unknown publisher is not.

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

## Update

Install the newer `.msi` the same way, **without** `SERVER` and `ENROLL_TOKEN`:

```powershell
msiexec /i C:\Users\You\Downloads\wasted-youth-tracker.msi
```

The PC keeps its identity: no new token is needed and it stays in the web interface as the same
device.

## Remove it (parents only)

The client cannot be uninstalled without you, even by someone with an administrator account.

1. In the web interface, open the device and press **Uninstall code**. You get a short code
   (for example `K7QM2-9XWPD`). It works once and expires after 30 minutes.
2. On the PC, in an administrator PowerShell:

   ```powershell
   msiexec /x C:\Users\You\Downloads\wasted-youth-tracker.msi UNINSTALL_CODE=K7QM2-9XWPD
   ```

   (Use the same `.msi` version that is installed.) If the code is wrong, expired or missing,
   the program stays installed and keeps running. The device then shows as "uninstalled" in the
   web interface.

"Apps & features" in Windows Settings cannot ask for the code, so it will refuse; use the command.

**If the PC is offline.** The code is checked by the server, so the PC must reach it. Connect the
PC to any network that can reach the server (a phone hotspot is fine) and run the command again.
There is no code that works without the server on purpose: it could be used by anybody.
If the server no longer exists, ask whoever runs it for help removing the service by hand.

## Problems

| Symptom | What to do |
|---|---|
| "Only a parent can remove Wasted Youth Tracker" | You ran an uninstall without `UNINSTALL_CODE`. See above. |
| Install fails, "token ..." | The token is used or expired. Make a new one. |
| Install fails, "server cannot be reached" | Open the server address in a browser on that PC; check the date and time of the PC (certificates). |
| Device does not appear | Wait two minutes; check the PC has internet; ask the administrator to look at `C:\ProgramData\WYT\wyt-service.log` (readable by administrators only). |
