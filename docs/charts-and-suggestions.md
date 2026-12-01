# Charts, CSV export and rule suggestions (P4-3, P4-5)

All pages are parent-only: with `AUTH_MODE=session` they sit behind the login like the rest of the admin UI; with
`proxy` the reverse proxy protects them. They are linked from the header of the admin console.

## Charts (`GET /charts?days=7|14|30|90`)

- **Daily time per child** (`ActivityTrendService::dailySeconds`): seconds of activity per calendar day in the
  server time zone, zero-filled, oldest first. Intervals that cross midnight are split between the two days.
  The window is 30 days by default and clamped to 1 to 90 days.
- **Trend chart**: one line per child. It is plain inline SVG built from numbers computed on the server
  (`TrendChartView`), so there is no script, no chart library, no CDN, and no inline style. A strict
  Content-Security-Policy (`script-src 'self'`, no `unsafe-inline`) keeps working. Colours are set with SVG
  presentation attributes; the few CSS rules live in `resources/styles/wasted.css`.
- **Side by side**: average per day, last 7 days and total per child, with proportional bars.

## CSV export (`GET /export/activity.csv?days=30&user=<child>`)

- Columns: `child,start,end,seconds,app_group,title,site`. Omit `user` for all children; an unknown child gives 404.
- The body is streamed (`GeneratorStream`): rows are read in keyset pages of 1000 by `(from_ts, title)`, so memory
  stays flat for long histories.
- Formula injection: a cell that starts with `=`, `+`, `-`, `@`, tab or CR gets a leading apostrophe; RFC 4180
  quoting is applied on top. Window titles are child-controlled text, so this matters.
- Every export is written to the audit log as `ExportActivityCsv` (parent, child or "all children", days).

## Rule suggestions (`GET /suggestions`)

`RuleSuggestionService` takes the unclassified titles of the last 14 days (all children) and groups them by the
part that most likely names the app: the last segment of `Document - App` / `Page | Site` titles, otherwise the
first non-numeric word. Groups are ranked by total time (top 8). The suggested regex is `.*<escaped name>.*`, the
same style as the "Block" action.

Each suggestion has a form (name and pattern editable) that posts `addRuleFromSuggestion` to `/`, which goes
through the normal `FormCommandFactory` -> `CreateRuleFromSuggestionCommand` -> command bus (audited, CSRF
protected). The command rejects patterns that are not valid regular expressions (HTTP 400). The new group still
has to be assigned to a budget, as with any other rule.

## Tests

`ActivityTrendServiceTest`, `ActivityExportServiceTest`, `RuleSuggestionServiceTest` (unit, with
`FakeActivityHistoryRepository` / `FakeActivityQueryRepository`) and `ChartsAndExportTest` (SQL and routes, through
`server/scripts/test-gate.sh`).
