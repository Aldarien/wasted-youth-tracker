# Changelog

## Unreleased

- Changed: a token now also refuses more than 1440 minutes in `setActivityMinutes` and `setOverrideMinutes` (a day), as it does for `minutes_day`. The signed-in parent is not held to it.
- Changed: the console pages (overview, a child, alerts, charts, the weekly report, suggestions, the CSV export, pattern checks) and their buttons now read and act through the same code as the parent API, so a page and the API cannot say different things; the pages look the same. The overview loads with about a quarter fewer database queries.
- Fixed: the "Get started" steps took a child named `0` for no child at all.
- Added: the parent API `GET /setup` says how far the first-run setup is (the first child, its Total limit and that limit's daily minutes), the facts the console's "Get started" steps show.
- Fixed: an unexpected failure in the parent API now answers `500` with the JSON error `internal_error` (a fixed message, never cached) instead of a plain-text page; the cause is logged.
- Added: an MCP server (`mcp/`, a Docker image) that lets an AI assistant such as Claude Code or Claude Desktop read what the console shows and do everyday parent tasks through the parent API, within the token's level. It sends the child's activity data to the AI provider; setup is in `mcp/README.md`.
- Changed: adding a child now rejects names with `/`, longer than 32 characters, or already taken (letter case does not make a name new). An activity or limit that does not exist is refused when linking (instead of an error page), and so is linking an activity to a limit it already counts against.
- Added: the parent API can run the console's actions with an access token, within its level (`POST /actions/{name}`, and `GET /actions` to list what a token may run; `docs/api/parent-v1.md`), and gives "N more minutes now" (`grantMinutes`: today only, 1 to 240 minutes, any limit of that child that has daily minutes). A token writes only the settings the console forms offer, never `retention.*`. Each action is recorded in the audit log with the token.
- Changed: approving a time request now also unlocks the limit for today and is refused for a limit with no daily minutes, as `grantMinutes` is. The console forms are stricter: an impossible date (`2026-02-31`) is refused, and **Block now** accepts only now, today or forever.
- Changed: **Allow today** and **Unlock** now also take away a zero-minute block of that day (what **Block now** sets); minutes that give time stay. A **Block now** with Forever is not undone.
- Changed: a token now refuses setting values above a ceiling, as a typo guard (not a security control): `sample_interval_seconds` 300, `warn_seconds`, `grace_period_seconds` and `offline_grace_period_seconds` 3600, `kill_after_seconds` 600, `unassigned_daily_minutes` and `minutes_day` 1440. The console forms are unchanged.
- Fixed: a child name is limited to 32 bytes, not 32 characters (an accented letter takes 2, an emoji 4), as the database column holds; a longer name is refused instead of failing with a server error. Two simultaneous requests adding or renaming to the same name now get "That child already exists." instead of an error page.
- Fixed: **Block now** with Forever now also zeroes today. Before, minutes given for today (a grant or an approved request) kept the limit open until midnight.
- Changed: the parent API `GET /activities` now lists every limit of every child in `activities[].limits`, each with `counted` (`true` when the activity counts against it); before it listed only the limits the activity counted. Clients that need the old list keep the entries with `counted: true`.
- Added: daily minutes per child on each activity card. Renaming an activity now also renames its own limits. The parent API activities read gains `minutes_day` and `own`.
- Fixed: Cancel in the confirm dialog of **Block now**, **Allow today** and **Block this window** still submitted the form. Cancel now submits nothing.
- Fixed: the limits form said that empty daily minutes meant unlimited. Without time windows such a
  limit gives no time; with them only the windows restrict the day. Existing limits work as before.
- A new child's Total limit now really starts with the global `total_limit_minutes_day` value when that
  is a whole number above 0. With the default of 0 no daily minutes are stored, which gives the same
  time and still lets you set time windows alone. Existing children are not changed.
- Fixed: the audit log names the entry added to a block or allow list (mode, kind, pattern and end
  time) instead of the word "AccessRule".
- Fixed: the tooltips of **Allow today** and **Unlock** promised time. They only lift a limit's `locked`
  setting: they add no minutes, open no time windows and do not undo **Block now**.
- The parent API no longer has the `unlimited` field of a limit: no limit can be unlimited.
- New optional `ca.conf` drop-in so the alert and report jobs trust your own certificate authority
  (an ntfy or mail server with a private certificate); see the Quadlet README.
- A failed ntfy notification now logs the reason (name lookup, refused connection, certificate),
  without the topic address or the token.
- `wyt-fetch-client` now removes the installers of older versions from the client folder once the
  latest release has been fetched. Update `fetch-client.py` on the server with `wyt-deploy`.
- Parent access tokens: with `AUTH_MODE=session`, a new Access tokens page creates and revokes tokens
  for the parent API (`docs/api/parent-v1.md`).
- The parent API can read what the console shows: today at a glance, each child, recent activity,
  activities and patterns, settings, PCs and accounts, alerts, trends, the weekly report, suggestions,
  the audit log, a pattern preview and check, and the CSV export (noted in the audit log, as in the
  console). Nothing can be changed through it.
- The text above the Parent activity list now says it holds changes made here or with an access token.
- Updating changes the database (a new `parent_tokens` table and a column in the audit log); the
  migration (`php bin/migrate.php`) runs on deploy.
- Fixed: unknown addresses and wrong methods now answer 404 or 405 instead of 500, with JSON errors
  under `/v1/` and `/api/parent/`.

## 0.1.21

- Window-title patterns are now matched by the app instead of the database: accented letters and ñ
  ignore case like other letters, and a dot stands for one letter. A pattern is checked while you type.
  A saved pattern that is no longer valid is pointed out on the Activities screen.
- Activities have a pattern builder: choose how the window title must match, type the words, and see
  which window titles of the last 30 days the pattern would catch before saving it.
- Saving a window-title pattern that is not a valid regular expression now says so, instead of failing
  with a server error.
- The Devices screen is tidier: each PC's Windows accounts start folded away, an account is changed in a
  box opened with Edit, and the buttons in the list are smaller (full size on phones).
- The Activities screen is tidier: each card shows how many patterns and sites it has and its
  "Counts against" switches; press Edit to change patterns and sites, rename or delete.
- An activity can now list sites. A browser window on a listed site (or a subdomain of it) is counted
  in that activity whatever its title says, ahead of every title pattern. Use it for school sites
  instead of a pattern on the browser profile's name, which counts everything done in that profile.
  "Reclassify activity from" re-sorts older history by site too. The PC client needs no update.
- Fixed: the screen said lower priority numbers are checked first, but the higher number wins. The
  text is corrected (your rules behave as before), and the "Browsers" template now gets a low number
  so it no longer takes windows from other activities.
- Fixed: the "Counts against" switches were drawn on a blue button background.
- The window lists (recent windows, apps not sorted yet, sites today and a child's history) now show
  the PC and the program. Press the program name to see its full path and, for a browser, the
  address of the page.
- What is collected grew: the server now stores each program's path and the full address of the pages
  visited, search words included, for as long as it keeps the activity history. The path and address
  need the new PC client; history recorded before this has neither.

## 0.1.20

- New alerts, such as a child asking for more time, now appear by themselves, within about 15 seconds,
  without reloading: in the banner of every page, in the list on the Alerts page and in the number in
  the menu. The Alerts page lists what is open as before.
- An activity such as "School" can now stop counting against a child's Total limit: switch the Total
  off in that activity's "Counts against" and give it a limit of its own. "Everything else" always
  counts against the Total. The PC client (new version needed) no longer logs the child off, locks or
  shuts down at the end of the Total while only such activities are open and one of them still has
  time; it does as soon as something that counts is open, or when that time ends.

## 0.1.19

- Fixed: the minutes a parent gives when a child asks for more time were counted from the time
  already left, not from the time already used, so a child who had used up the day stayed at zero (or
  below) after "Give N min". The child is now left with exactly the minutes given.
- Fixed: "Give N min" did nothing outside the child's allowed time windows (for example at 15:50 with
  17:00-19:00 allowed), because the window still said the time was used up. It now also opens a window
  from that minute for the minutes given, for that day only, merged with the usual ones.
- A limit that is outside its allowed time windows now says "opens at 17:00" on the Dashboard and the
  child's page, instead of "0 min left".

## 0.1.18

- An approved client update now also installs while only an account that is not tracked (a parent's)
  is signed in, within about 5 minutes. PCs need this version first: to reach it, sign in to a
  child's account once.
- The Dashboard and a child's "Right now" and "History" tabs update by themselves every 15 seconds,
  without reloading the page. The old refresh had stopped running. The "Rule template" menu works again.
- `wyt-deploy` screen: when the latest release is newer than the installer in the client folder, the
  screen says so and Enter offers to run `wyt-fetch-client` (needs that optional unit).

## 0.1.17

- Fixed: "When the time is up" and "When the child signs in again" never did anything. Since they were
  added, the server did not tell the PC which limit is the child's total. Updating the server fixes it,
  including for PCs that are not updated (those still need a window open to be signed out).
- Fixed: the page shown after adding a device now names the installer file in the server's client folder.
- Settings changed on the server (block and allow lists, "When the time is up", timing) now reach the PC
  with its next report, about every 15 seconds, instead of within 5 minutes. Needs the new server and the
  new client; each still works with the other's older version, at the old pace.
- "When the time is up: lock / log off" now also happens when the child has no window open. Before, an
  empty desktop stayed signed in.
- The service log says which end-of-time actions an account has, when they arrive and when they change.

## 0.1.16

### Client updates
- The devices page can update a PC: press **Update to X.Y.Z** and the PC downloads the installer
  from your server and installs it by itself (https only). Clients before 0.1.16 need one last
  update by hand. The installer is not signed with a release key: whoever controls the server
  controls what the PCs install. Not yet run on a real PC.

### wyt-deploy screen
- Short key line with a `?` help screen; files listed by name under their folder; unchanged files
  hidden until `.`; the header shows the installed and chosen versions; `i` shows release notes.
- Updates of optional files you installed are preselected in the screen (`--yes` is unchanged).
- Enter shows one confirmation (write, pull, restart) and then each step as it happens. After a
  failed pull nothing is restarted. A failed restart is now reported as failed.
- Long menus scroll, and Esc cancels a text prompt.

## 0.1.15

### Console
- Dark theme: Auto (follows the system), Light or Dark, switched in the page header.
- Spanish: the console, the weekly report, alert messages, emails and ntfy texts. Switched in the
  header (else the browser's language); `APP_LANGUAGE=es` sets the default and is the language of
  alerts and emails. The notices on the child's PC, refusals that name a value, audit log action
  names and command line output stay in English.
- The dashboard's child cards have one frame and a button to the child's page.
- Fixed: the daily-minutes box under "Get started" was squeezed to a few letters.
- The settings (for everyone and per child) are named fields with their defaults; block and allow
  entries are no longer repeated there as raw keys, and a limit no longer repeats its own fields in
  a table.
- Fixed: double frames around the lists of children and activities, the priority field running into
  the pattern, and "Open page" is a button.
- Each child's page has a **History** tab: the windows used in the last 90 days, by day, newest
  first.
- The recent window titles and the history show which PC was used. Activity recorded before this
  update has no PC.

### Fixes
- The times in the dashboard's recent activity feed are shown in `APP_TIMEZONE` (they were in UTC).

## 0.1.14

Same as 0.1.13 (whose Windows build failed on a test that assumed "/" in paths); the test is fixed.

## 0.1.13

### Site filter
- A blocked site no longer loads at all. The service runs a small local proxy (127.0.0.1:17180) and
  sets the browsers to use it (Chrome, Edge, Brave, Chromium by machine policy; Firefox and its
  forks by `policies.json`), locked so the child cannot change it. The account is found from the
  connection, so a parent on the same PC is not filtered. The address-bar check stays as the second
  line. `wyt-service remove-filter` takes the settings away by hand. Not yet run on a real PC.

### Fixes
- Blocked sites and programs are now really closed. The service cannot see the child's session, so it
  dropped the pending close (and the kill after it) before sending it. The title check now uses the
  helper's last window listing, and ending a program that survived the close is done by the helper.
- The "blocked" notice is a Windows notification instead of a window. If Windows cannot show one,
  the window is now readable: its own "Blocked" title, a one-line message and the titles as a list
  (it used the "Time is up" window, with the titles cut off).

## 0.1.12

### Blocking
- A blocked site or program is now noticed within about 3 seconds instead of at the next report
  (every 15 seconds): between two reports the client looks at the windows again, locally, and starts
  the short grace for blocked ones. Nothing extra is sent to the server, and only accounts that have
  block or allow lists are looked at.

### Diagnostics
- The service log now says which access rules reached each account (blocked and allowed sites and
  programs) and, once per site, what it made of each browser window: the host read (or "not read") and
  the verdict. This is to find out why a site is not blocked; page paths are never logged.

### Settings
- `APP_TIMEZONE` (for example `America/Santiago`) sets the time zone of the whole console: the times
  shown, the start of "today" for the daily limits and the weekly report. Until it is set the times
  are in UTC. Set it in `wyt.env` (`wyt-deploy --set APP_TIMEZONE=America/Santiago`) and restart.

## 0.1.11

### Fixes
- Websites are now recognised in Firefox and LibreWolf. Their address bar is a combo box for Windows,
  not a text field, and the client only looked at text fields, so it never saw a site and block rules
  by website never applied. (Chrome and Edge were not affected.) An address bar found by its exact id
  is now preferred over a page field that merely has "address" in its name.

## 0.1.10

### Server console
- The Activities panel is simpler: one card per activity, each pattern on one line, rename and delete
  folded away, and "Counts against" are switches that show whether the activity counts against each
  limit (the Total limit is shown locked on: it always counts).

### Fixes
- Deleting an activity failed when its history matched one of its own patterns (the database refused
  the delete). Its patterns are removed first, so the history falls back to the next best match or to
  Everything else.
- Windows client: the address bar is also recognised when the browser is not in English (Spanish,
  German, French, Portuguese, Italian ...). `wyt-helper.exe --probe-address` shows what Windows sees
  in a browser window, to find out why sites are not recognised (docs/installing-client.md).

### Client version
- The Windows client reports its version with every request (`X-WYT-Client-Version`). The devices
  list has a Version column and flags a client as Outdated when the installer in the client folder is
  newer. Devices that have not reported one yet (older clients) show a dash.

### Logo
- A logo (a clock face with the time still available as a green arc; source `branding/logo.svg`) in
  the header of every console page and the sign-in page, and as the browser tab icon.
- Windows client: the icon of `wyt-setup.exe` and `wyt-helper.exe` and of the helper windows, the
  icon of the client in Apps and features, and the images of the installer wizard.

## 0.1.9

### Fixes
- Renaming a child to the same name in another letter case (or accents) was refused with a bare
  400 because the database treats them as the same name. It now works, and a refused rename says why.
- The "limit is locked" lines of Needs attention can be dismissed for the day, like the others;
  dismissing a second line no longer brings the first back.

### Server console
- The buttons of the Windows account rows are compact; only the main action is filled.

### Deployment
- `wyt-deploy` can pull the image or restart the application units on their own, with no file
  changes: `u` and `r` in the screen, or `--pull` and `--restart` on the command line. They use the
  image the installed units name.

## 0.1.8

### Server console
- A child can be renamed (Technical settings on their page). History, limits, block and allow lists,
  settings and Windows accounts move with the name; a name in use is refused.
- The header folds into a Menu button on a narrower screen; the parent activity and recent window
  feeds scroll and offer 10, 25 or 50 rows (the feed now returns up to 50 per child); the "Needs
  attention" lines about unsorted apps can be dismissed for the day; the ignore and watch process
  settings are explained next to the client settings.

### Deployment
- `wyt-deploy` detects the container runtime (podman, docker or kubectl; or `--runtime`,
  `WYT_RUNTIME`, `"runtime"` in `deploy.json`) and says which it uses. Only podman is installed for;
  docker and k8s stop with a clear message instead of failing on missing `systemctl` or units.

## 0.1.7

Fixes and more layout work on the console. The Windows client code is unchanged (the installer is
rebuilt as 0.1.7 so the release tag matches the version).

### Fixes
- Every save on a child's page failed (HTTP 500 in the log: its forms post to the page itself and
  only GET was routed). The server now accepts them and returns to the page.
- The "how long" choice of the block and allow form only shows for "Allow for a while".

### Server console
- One header (title, navigation with the current page marked, status, sign out) on every signed-in
  page; a panel with one block of content uses the whole width (alerts, report).
- A child's page sections are real tabs, remembered per page.
- Recent window titles are a feed with a "Sort or block" box; unsorted windows are grouped by app
  on the dashboard.
- The block and allow switches, the Dismiss button and the chart time range are laid out as aligned
  rows and joined buttons.

## 0.1.6

Console layout fixes and image pinning in `wyt-deploy`. The Windows client code is unchanged (the
installer is rebuilt as 0.1.6 so the release tag matches the version).

### Server console
- Static files carry a version in their URL, so a new release's styles and scripts load at once
  instead of after the one-week browser cache (stale styles left the alert toasts unstyled).
- A client error in "Needs attention", on the child cards and on the child page has a **Dismiss**
  button; it shows again only when the client reports a different error.
- One height and text size for every field and button; the header links, status and Sign out line
  up; the limit, exception, switch and mapping forms use label/field/button columns; the rule
  suggestions are one block per app.
- A **?** tooltip explains each setting (limits, one-off changes, block and allow lists, time-up
  actions, activities, patterns, global settings, retention, check-in interval), and the
  "Everything else" activity says what it holds and what Count it / Stop counting do.

### Deployment
- `wyt-deploy` pins the image: deploying release `vX.Y.Z` writes `Image=...:X.Y.Z` into the units
  and pulls that tag, instead of leaving `:latest` (a stale local `latest` kept the old version
  running after an update). Branch deploys keep `:latest`.

## 0.1.5

Block and allow lists, ending the session, temporary exceptions, asking for more time, a page for each
child and friendlier wording. Server and Windows client change together: update the server first, then
the PCs (an older client ignores the new settings and keeps working). The new Windows behaviour
(sign-out, lock, shutdown, address-bar reading, the new dialogs) has only been type-checked for
Windows; run the rows AL-01 to AL-10, UI-1 and UI-3 of `docs/client-parity.md` in the VM.

### A page for each child, friendlier words
- Each child has a page (`/children/<id>`): right now, time limits, blocked and allowed sites and
  programs, Windows accounts and technical settings. Forms there return to the page. The console
  lost the Time Budgets, Sites and Block & allow tabs: the lists for everyone are under Settings,
  the sites report and its Block button are on the Dashboard.
- Words: "time budget" is now "time limit", "app group" is "activity", the catch-all group is
  "Everything else". Dashboard, alerts and the child page use the same ones.
- The child's time-low and time-up dialogs are written for a child (a bullet per window, no table)
  and the time-up one has the **Ask for more time** button. This replaces the AHK table of CB-138/139.

### Access lists and ending the session
- Server: per child, block and allow lists for sites (by URL: `youtube.com` or `youtube.com/shorts`)
  and programs, optional "only allowed" modes, and what happens at the end of the time (nothing,
  lock, sign out) and when the account signs in again after the time was used up (nothing, lock,
  sign out, shut down). Served as `access` and `enforcement` in `GET /v1/config`.
- Client: blocked windows are announced and closed after 5 seconds; allowed ones are counted but
  never closed for a time limit; the session is locked, signed out or shut down through the helper.
  A shutdown becomes a sign-out while other accounts are signed in.
- Client: the helper reads the browser's address bar (UI Automation), so a site rule can name a part
  of a site (`youtube.com/shorts`). The text is sent to the service in the window list; only the host
  goes on to the server.
- Temporary exceptions: "Allow for a while" lifts a block for 15 minutes to 8 hours and ends by itself
  (`except_sites`, `except_apps`, `expires_at` in `GET /v1/config`; the client fetches the settings
  again when the first one ends).
- Ask for more time: the "you will be signed out" message has an **Ask for more time** button.
  `POST /v1/time-request` raises a `time_request` alert (console, email, ntfy; one per child per ten
  minutes); the parent answers *Give 15/30/60 min* or *Say no* in Alerts.

## 0.1.4

Deployment fixes found while installing 0.1.3. Server and Windows client code are unchanged (the
installer and the setup launcher are rebuilt as 0.1.4 so the release tag matches the version).

### Deployment
- Fix: `wyt-deploy` restarted the changed units before offering the image pull, so they started the
  old image again, and it pulled the release tag (`:0.1.3`) while the units run `:latest`. It now
  pulls the image the units name first, then restarts the changed units and, after a pull, the
  application units in order (migrate, assets, php, web).
- Fix: with one settings file per context `wyt-deploy` wrote `EnvironmentFile=-%E/wyt/email.env`
  for the optional ones. Quadlet does not know the `-` prefix (it passes the path to
  `podman --env-file`), so those units failed. The lines have no `-` now and the tool creates the
  missing (empty) settings files instead. Run `wyt-deploy` again to rewrite the units.
- Fix: `wyt-deploy` did not offer the newest release (v0.1.3) in the version list: GitHub's release
  list endpoint lagged behind while `releases/latest` already answered it. The latest release is now
  asked for separately and listed first, and a failed lookup prints a note instead of an empty list.

## 0.1.3

### Deployment
- `wyt-deploy` lists the drop-in `.conf` files you made yourself next to the units and timers
  (group `yours`, never touched) and lets you keep your own unit edits line by line as overrides.

### Windows client
- **Setup launcher** `wasted-youth-tracker-X.Y.Z-setup.exe`: one file that asks Windows for
  administrator rights itself and runs the installer it carries. Double-clicking the plain `.msi`
  could not give the installer an administrator token and stopped with "must be installed by a
  Windows administrator". The release attaches both files; the devices tab offers the launcher.

### Server
- Alerts appear as toasts (bottom-right corner, hide one with the cross) instead of a banner.
- The tab you were on stays open after a form action (it is remembered per browser tab).
- Copy buttons for the enrollment token, the server address and the install command on the "Device
  added" page. The PowerShell command now names the real MSI file, runs from the current folder,
  writes `%TEMP%\wyt-install.log` and prints the exit code.

## 0.1.2

`wyt-deploy` grows into the way to manage a Quadlet host. Server and Windows client code are
unchanged (the installer is rebuilt as 0.1.2 so the release tag matches the version).

### Deployment
- `wyt-deploy` screens: a diff pane beside the file list, paging, coloured bars, and key help that
  always stays visible (messages show above it).
- Choose the folders for units, timers, config files, the client folder and the tool with a folder
  browser; menus for true/false and choice settings, a file picker for a settings context.
- One settings file per context (`wyt.env`, `db.env`, `email.env`, `ntfy.env`, `fetch-client.env`)
  with `--split-env`; units read the files their contexts need.
- `l` edits generated drop-ins: required mounts (`RequiresMountsFor=`) and override lines per unit.
- `m` on a unit you edited by hand lists your changed lines and lets you keep or ignore each one
  as an override, then the unit is replaced by the repository version (`--adopt UNIT` without a
  terminal).
- Units keep their `%E` and `%h` references; the tool warns when a folder differs from them.
- `wyt.env.example` sets `AUTH_MODE=session`; the e2e run pins `AUTH_MODE=proxy`.

## 0.1.1

Server and deployment changes found while deploying 0.1.0 on a real Podman host. The Windows
client code is unchanged (the installer is rebuilt as 0.1.1 so the release tag matches the version).

### Server
- ntfy push notifications for alerts and the weekly report (`NTFY_URL`, optional token), next to
  email. Each channel is independent and an alert is sent once per channel; a failing ntfy server
  never breaks the job. `php bin/test-notification.php` sends a test message through every
  configured channel.
- The weekly report job exits 0 with a log line when no channel is configured (the report is
  always at `/report`) instead of failing.

### Deployment
- Podman Quadlet fixes: the nginx `conf.d` tmpfs uses `mode=1777` (Podman rejects `uid=`), timers
  go to `~/.config/systemd/user` (Quadlet ignores them), and `wyt-alerts` no longer needs the SMTP
  secret (`smtp.conf.example` drop-in for email, `ntfy.conf.example` for the ntfy token).
- Traefik label example in `wyt-web.container`, `AUTH_MODE=session` in `wyt.env.example`.
- `wyt-deploy`, a terminal UI run on the server that fetches the deployment files of a release and
  places them where `deploy/manifest.json` says, with diffs, backups and no silent overwrite of
  local edits. It also lets you choose the target folders, generate drop-ins (`RequiresMountsFor=`,
  labels) from `deploy.json`, and edit `wyt.env` with validation (secrets go to Podman secrets).
- Optional `wyt-fetch-client` unit that downloads the MSI from a private GitHub release into the
  client download folder.
- One `vX.Y.Z` tag now builds and publishes the image and creates the GitHub Release with the MSI
  and its SHA-256 (`release.yml`).

### Documentation
- Hyper-V test VM recipe: switch before VM, Default Switch for a server on the network,
  removing switches; the unsigned-installer and signing options in `docs/installing-client.md`.

## 0.1.0 (first release of the Rust client and the v1 server)

Fork of zieren/wasted-youth-tracker, rebuilt as a Windows parental-control system: PHP 8.4 server
plus a Rust client that replaces the AutoHotkey script.

### Server
- Parent accounts with login and sessions, CSRF protection and login throttling, audit log,
  TLS and security headers (`FORCE_HTTPS`), retention settings in the UI, backup and restore scripts.
- Signed device API `/v1`: enrollment with single-use tokens, signed `config` and `rx`
  (Ed25519, nonce, 5-minute window), offline batches with client timestamps and idempotency
  keys, device revocation, parent-issued uninstall codes. Contract fixtures and specification
  in `docs/api/`.
- Account mapping (a Windows account is tracked for a child, untracked, or unassigned and
  prompts the parent), weekly report and alert emails, charts and CSV export, rule suggestions,
  mobile-friendly UI, optional Prometheus metrics.
- Parents can download the Windows client from the app (`CLIENT_MSI_DIR`, a mounted folder).
- Production image (non-root, read-only root, health and ready endpoints), Podman Quadlets in
  `deploy/quadlet/`, Kubernetes manifests in `deploy/k8s/`.

### Windows client (`client-rs/`)
- Service (SYSTEM) with one enforcer per Windows account, per-session helper over a named
  pipe (dialogs, sounds, window enumeration), DPAPI-protected device key, encrypted offline
  queue and limit cache, debug mode.
- MSI installer (WiX) with a wizard for server address and enrollment token, silent install
  (`SERVER=` / `ENROLL_TOKEN=`), upgrade, repair, and uninstall that needs a parent code.
  Secrets never enter the installer log data. The MSI is **unsigned**.
- Automated Windows checks on a hosted runner (`windows-checks` workflow), manual checklist in
  `docs/client-parity.md`.

### Known limitations
- The client has been exercised by the automated Windows checks only; the manual rows of
  `docs/client-parity.md` (interactive desktop, several accounts, reboots) are not yet signed off.
- The AutoHotkey client (`client/`) and the legacy `POST /rx` and `GET /config` endpoints are
  still in the repository until that sign-off.
- The Quadlet and Kubernetes files were verified in Docker, not on a Podman host or cluster.
- `ShutdownTime` (CB-160..165) is dropped by decision; the one-click bootstrapper (P3-13) and a
  Helm chart are not planned for this release.
