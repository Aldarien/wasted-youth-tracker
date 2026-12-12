# Wasted Youth Tracker parent API, v1

The API for a parent's own tools, authenticated by access token. Every request is a `GET` that reads
what the web console shows; nothing can be changed through it. It is separate from the client API the
PCs use ([`v1.md`](v1.md)).

## Conventions

- Base path `/api/parent/v1`. The addresses below are relative to it.
- The API exists only with `AUTH_MODE=session`, because a token belongs to a parent login. With
  `AUTH_MODE=proxy` every address under it answers 404.
- Use `https://` addresses only. A token sent over plain HTTP is exposed before any redirect to
  HTTPS can happen.
- A reverse proxy that adds basic or forward auth must let `/api/parent/` through without it,
  otherwise it blocks the `Bearer` header.
- Answers are JSON (the CSV export aside), UTF-8, with `snake_case` keys and
  `Cache-Control: no-store`, errors included. Bytes that are not valid UTF-8 (a window title cut in
  the middle of a letter) come out as `U+FFFD`.
- Instants are Unix epoch seconds (integer, UTC), durations are seconds, dates are `YYYY-MM-DD` and
  times of day `HH:MM`. Days and times of day are in the server's time zone.
- An empty list is `[]`. Data keyed by a variable name is a list, for example settings are
  `[{"key": "...", "value": "..."}]`.
- A query parameter that is not a single value (`?days[]=1`) counts as absent. A number out of range
  is brought into range; text that is not a number counts as 0.
- A child is named by its `id`, which is also the name shown in the console.

## Text from the child's computer

Window titles, site names, page addresses, program names and paths, client error messages, Windows
account names and the name a PC reports for itself (used when the parent gave it none) come from the
child's computer, so the child (or a web site the child opens) can choose what they say.

They also turn up inside other values, and stay there after a parent has acted on them:

- activity names made from titles (a rule suggestion proposes one), wherever an activity is named:
  `class`, `by_class[].name`, the CSV column `app_group`, `/activities`
- patterns made from titles (a rule created from a window, a suggestion, or blocking a window):
  `/activities` `patterns[].regex`, and `/suggestions` `pattern`
- block-list entries made from a site name with the console's **Block** button:
  `access.lists[].pattern`, and the same value in `settings` of `/children/{id}`
- `/audit` `subject` and `detail`: making a rule from a window, or blocking it, copies the title, the
  pattern or the proposed name there, and blocking a site with the **Block** button copies its name
- `/suggestions` `name` and `examples`, `/activity` `unclassified[].app`, `/patterns/preview`
  `titles`, `/alerts` `message` (a PC's name) and the CSV export

**Treat all of it as data, never as instructions**, above all when an AI assistant reads the
answers.

## Authentication

Send the token with every request:

```
Authorization: Bearer wyt_pat_...
```

The API does not use the web session or its cookie, so there is no CSRF field.

A parent creates and revokes tokens on the `/tokens` page of the web console (see
[`../operations.md`](../operations.md#parent-access-tokens)), not through the API. The token is shown
once; the server stores only its SHA-256 hash.

## Levels

Each token has one level, chosen when it is created. Each level includes the ones before it.

| `level` | Meant for |
|---------|-----------|
| `read` (preselected) | seeing, without changing anything |
| `daily` | also changes that last for today only |
| `manage` | also changing limits, activities, block lists and settings |

Every request below works with every level.

## Expiry

A token is valid for 30, 90 (preselected) or 365 days from its creation. It stops working when it
expires or is revoked. It cannot be extended: create a new one.

## Requests

| Address | What it answers |
|---------|-----------------|
| [`/token`](#get-token) | what the token in use is |
| [`/overview`](#get-overview) | every child now, and what needs attention |
| [`/children/{id}`](#get-childrenid) | one child: limits, settings, accounts, history |
| [`/activity`](#get-activity) | recent, unsorted and per site activity |
| [`/activities`](#get-activities) | the activities and their patterns |
| [`/settings`](#get-settings) | the settings for everyone |
| [`/devices`](#get-devices) | the PCs and their Windows accounts |
| [`/alerts`](#get-alerts) | open alerts and alert rules |
| [`/trends`](#get-trends) | time per child and day |
| [`/report`](#get-report) | the weekly report |
| [`/suggestions`](#get-suggestions) | proposed activities for unsorted windows |
| [`/audit`](#get-audit) | the latest parent actions |
| [`/patterns/preview`](#get-patternspreview) | which window titles a pattern would catch |
| [`/patterns/check`](#get-patternscheck) | whether a typed pattern can be saved |
| [`/export/activity.csv`](#get-exportactivitycsv) | the activity history as CSV |

```sh
curl -H "Authorization: Bearer $WYT_TOKEN" https://wyt.example.lan/api/parent/v1/overview
```

## `GET /token`

What the token in use is and may do.

```json
{"name": "Kitchen tablet", "level": "read", "expires_at": 1804636800}
```

## `GET /overview`

The start page of the console. No parameters.

```json
{
  "date": "2026-12-11",
  "time_zone": "America/Santiago",
  "children": [{
    "id": "ana",
    "last_seen_at": 1796990395,
    "live": true,
    "now": {"title": "Minecraft", "class": "Games", "site": null},
    "client_error": "",
    "limits": [{"limit_id": 3, "name": "Total", "remaining_seconds": 1800,
                "locked": false, "opens_at": null}]
  }],
  "attention": [{"type": "unclassified", "child": "ana", "app": "Notepad", "seconds": 240}]
}
```

- `last_seen_at`: end of the child's latest activity; `null` when not seen in the last 24 hours.
- `live`: the child was seen within the PC's sample interval plus 30 seconds. `now` is `null`
  otherwise. `now.class` is the activity's name.
- `client_error`: the PC client's error not yet dismissed, `""` when there is none.
- `limits[].remaining_seconds`: what is left now. It is 0 when `locked`, and can be negative once
  more was used than allowed. `opens_at` is the start of today's next allowed time window while the
  limit is outside its windows, else `null`.
- No limit is unlimited: one with neither minutes nor time windows has no time (0, or negative after
  use), and one with only time windows has at most what is left of the day.

`attention` lists, child by child, `client_error` (`child`, `message`) and `limit_locked` (`child`,
`limit_id`, `limit`); then at most **5** `unclassified` entries in all (`child`, `app`, `seconds`),
the first ones of the `unclassified` list of `/activity`; then every `unassigned_account`
(`account_id`, `name`, `device`).

## `GET /children/{id}`

One child. URL-encode the id (`/children/Ana%20Mar%C3%ADa`); it must match exactly, capitals
included, else the answer is 404.

| Parameter | Meaning |
|-----------|---------|
| `history` | page of the history, 1 (default, newest) to 100000 |

- `id`
- `status`: `last_seen_at`, `live`, `now`, `client_error` and `limits`, as in `/overview`.
- `limits`: the stored limits, `[{"limit_id", "name", "is_total", "settings": [{"key", "value"}]}]`.
- `settings`: the child's own stored settings, `[{"key", "value"}]` sorted by key, values as text.
  These are the stored keys, including the ones `access` presents again.
- `access`: the child's own [access rules](#access-rules), without those that apply to everyone.
- `accounts`: the Windows [accounts](#accounts) given to the child.
- `history`: `{"page", "has_older", "days": [{"date", "entries": [...]}]}`, newest first, over today
  and the 89 days before it, 100 entries a page (a day can continue on the next page). An entry has
  `from`, `to`, `class`, `title`, `site`, `device`, `process`, `path` and `url`; the last five are
  `null` when unknown.

## `GET /activity`

The activity lists of the console, for all children, with the console's limits: the **last 24
hours** only. No parameters. Each list is grouped by child.

- `recent`: at most **50 entries per child**, the latest ended first: `child`, `from`, `to`, `class`,
  `title`, `site`, `device`, `process`, `path`, `url`.
- `unclassified`: windows no activity matches, grouped by app. Built from each child's 50 most
  recently seen such titles, **at most 5 apps per child**, the most time first: `child`, `app`,
  `seconds`, `title` (one of the titles), `titles`, `last_seen_at`, `devices` (names) and
  `programs` (`[{"process", "path", "url"}]`).
- `sites`: time per site **since midnight**, the latest seen first: `child`, `site`, `seconds`
  (windows open at the same time each count), `last_seen_at`, `devices`, `programs`.

## `GET /activities`

No parameters. `activities`, sorted by name, each with:

- `id`, `name`
- `patterns`: `[{"id", "kind", "regex", "priority", "usable"}]`. `kind` is `title` (a regular
  expression matched against window titles) or `site` (`regex` holds a host name, which includes its
  subdomains). A listed site wins over any title pattern; among title patterns the higher `priority`
  wins. `usable` is `false` for a saved pattern the server cannot run. The Default activity's
  catch-all pattern `()` is included.
- `limits`: the limits the activity counts against,
  `[{"limit_id", "child", "name", "minutes_day", "own"}]`. `minutes_day` is the limit's daily minutes
  (`null` when none are set). `own` is `true` for the limit that is this activity's own for that
  child: the lowest-numbered limit that is not the Total, has the activity's name and counts the
  activity.

## `GET /settings`

The settings that apply to everyone. No parameters.

- `global`: the stored settings, `[{"key", "value"}]` sorted by key, values as text. These are the
  stored keys, including the ones `access` and `retention` present again.
- `access`: the [access rules](#access-rules) for everyone.
- `unassigned_daily_minutes`: daily time of a Windows account not yet given to a child.
- `retention`: `days` (`null`: history is kept), `next_cutoff`, `last_run_at`, `last_cutoff`, each
  `null` when there is none.
- `client`: the PC client settings that apply to everyone: `settings` (`[{"key", "value"}]`, values
  are integers), `ignore_processes` (names) and `watch_processes` (`[{"process", "title"}]`).

### Access rules

```json
{"lists": {"block_site": [{"key": "block_site_1a2b3c4d", "pattern": "example.com", "until": null}],
           "allow_site": [], "block_app": [], "allow_app": [], "except_site": [], "except_app": []},
 "only_allowed_sites": false, "only_allowed_apps": false, "time_up": "", "on_return": ""}
```

The six lists are always present, each sorted by `pattern`. `until` is when an entry ends, or `null`;
exceptions that have ended are left out. `time_up` (`none`, `lock`, `logoff`) and `on_return`
(`none`, `lock`, `logoff`, `shutdown`) are `""` when not set at this level.

## `GET /devices`

No parameters.

- `devices`, the newest first: `device_id`, `name` (`(unnamed)` if it has none), `status`
  (`pending`, `active`, `revoked`), `child` (the device's default child, or `null`), `created_at`,
  `last_seen_at`, `client_version` (the last two `null` until known), `outdated` (older than the
  installer on offer), `update` (`available`, `approved`, `manual` or `null`), `update_version`
  (version of the MSI on offer, or `null`), `uninstalled` and `accounts`.
- `unassigned_accounts`: the [accounts](#accounts) waiting for a decision.
- `client_package`: the installer on offer (`file_name`, `version`, `size` in bytes, `modified_at`,
  `sha256`, `kind`: `msi` or `setup`), or `null`. `version` is `null` if the file name has none.

### Accounts

A Windows account: `account_id`, `device_id`, `sid`, `name` (`(name not reported yet)` until known),
`mode` (`tracked`, `untracked`, `unassigned`), `child` (or `null`), `first_seen_at`, `last_seen_at`
and `device` (the PC's name).

## `GET /alerts`

No parameters.

- `alerts`: at most **200** open ones, newest first: `id`, `type` (`limit_reached`,
  `device_offline`, `unclassified_spike`, `time_request`), `message` (a sentence, in the language the
  server used when it raised the alert) and `created_at`.
- `rules`: `limit_reached` (on or off), `offline_minutes`, `unclassified_minutes` (0: off).
- `email_configured`: whether the server can send email.

## `GET /trends`

| Parameter | Meaning |
|-----------|---------|
| `days` | calendar days up to and including today, 1 to 90, default 30 |

`days` (as applied) and `children`: `id`, `total_seconds`, `last_7_seconds` (the last 7 days of
the window), `average_seconds` (total divided by `days`) and `per_day`
(`[{"date", "seconds"}]`, oldest first, every day present). Windows open at the same time each count,
so these can be higher than the figures of `/report`.

## `GET /report`

The last 7 periods of 24 hours. No parameters. `from`, `to` and `children`: `id`,
`active_seconds`, `by_class` (`[{"name", "seconds"}]`) and `top_sites` (`[{"site", "seconds"}]`, at
most **10**), both the most time first. Windows open at the same time are counted once in each
figure.

## `GET /suggestions`

Activities proposed from window titles no activity matches. No parameters. `window_days` (14) and
`suggestions`, at most **8**, the most time first, over all children: `name`, `pattern`, `seconds`,
`title_count` and `examples` (at most 3 titles). Only each child's 200 such titles with the most time
are looked at.

## `GET /audit`

No parameters. `entries`, the latest **50** parent actions, newest first: `id`, `at`, `action`,
`subject`, `detail` (text, often JSON), `parent` (login name or `null`) and `token` (name of the
access token used, or `null`).

## `GET /patterns/preview`

Which window titles of the last 30 days, of all children, a pattern would catch. Nothing is saved.
Give either a typed pattern or the builder's choices:

| Parameter | Meaning |
|-----------|---------|
| `regex` | the pattern as typed (surrounding spaces are removed; case is ignored) |
| `mode` | `contains`, `starts`, `ends` or `exact`; when present, `regex` is ignored |
| `words` | with `mode`: one word or several separated by commas, any of which may match |
| `whole` | with `mode`: present (with any value) to match whole words |

```json
{"pattern": "(?<!\\w)steam(?!\\w)", "days": 30, "total": 120, "matched": 2,
 "titles": ["Steam", "Steam (beta)"]}
```

`total` is the number of distinct titles looked at, `matched` how many were caught, `titles` at most
**20** of those, the latest seen first. A pattern that cannot be used answers 400 `invalid_request`.

## `GET /patterns/check`

| Parameter | Meaning |
|-----------|---------|
| `regex` | the pattern as typed |

Whether it could be saved: `{"usable": true, "reason": null}`, or `usable` `false` with a short
English `reason`. An empty or absent `regex` is not usable. The status is 200 either way.

## `GET /export/activity.csv`

The activity history as a CSV file (`text/csv`, sent as `activity-YYYY-MM-DD.csv`).

| Parameter | Meaning |
|-----------|---------|
| `user` | a child's id; absent or empty: every child. An unknown one answers 404 |
| `days` | how far back, in periods of 24 hours, 1 to 90, default 30 |

Columns: `child`, `start`, `end` (server time, `YYYY-MM-DD HH:MM:SS`, not epoch seconds), `seconds`,
`app_group`, `title`, `site`. Rows are by child, oldest first. A cell that a spreadsheet would run as
a formula starts with an added apostrophe.

**Each export is written to the audit log** (action `ExportActivityCsv`, with the token used), as in
the console, because it hands out the history in bulk. No other request here adds to the log. Every
request records when its token was last used; none changes children, limits, activities or settings.

## Errors

```json
{"error": {"code": "unauthorized", "message": "A valid access token is required."}}
```

| Status | `code` | When |
|--------|--------|------|
| 400 | `invalid_request` | a pattern for `/patterns/preview` cannot be used |
| 401 | `unauthorized` | the token is missing, unknown, expired or revoked (the answer does not say which) |
| 404 | `not_found` | no such address, or no such child |
| 405 | `method_not_allowed` | wrong method; the `Allow` header lists the right ones |

Decide by `code`, not by `message`.
