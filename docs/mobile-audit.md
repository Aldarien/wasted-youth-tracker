# Mobile audit (P4-6.1)

Method: the admin UI served by the dev image (php-fpm + nginx, disposable MySQL with two children,
long names, two devices, two alerts), opened in a real browser at 375 px and 768 px. A script measured
`scrollWidth` against the viewport and listed every link, button, input and select smaller than
44 px. Dashboard tabs were audited one by one. Pages: `/` (all 7 tabs), `/charts`, `/alerts`,
`/report`, `/suggestions`. `/login`, `/setup` and the device-added page use the same
classes (checked by reading the template, not in the browser: the stack ran with `AUTH_MODE=proxy`).

| # | Page | Problem (before) | Fix |
|---|------|------------------|-----|
| 1 | All tables (`.config-table`) | Page scrolled sideways: Settings 389 px, Advanced 407, App Groups 525, Children 753 px wide at 375 px; Children also 16 px over at 768 px | At <= 820 px each table scrolls inside its own box (`overflow-x: auto`); the page never scrolls sideways |
| 2 | All pages | Buttons and tabs 35-40 px tall; inputs, selects, submits 38-41 px; number input 30 px wide | Minimum 44 px for every control, number input min 72 px |
| 3 | Header, charts, alerts, report | Nav links ("Charts & export", range links, export list, "Review alerts", "Weekly report / Alerts") 17-20 px tall | Inline-flex links with 44 px minimum height |
| 4 | Header | Links dark blue on the navy header (poor contrast) | Light link colour inside `.app-header` |
| 5 | Alerts rules | Checkbox label 20 px tall | Label is a 44 px flex row, 24 px checkbox |
| 6 | Unassigned accounts, login, setup | Plain `<button>` had no styling or size | Shared button style, 44 px |
| 7 | Dashboard tab bar, child list, cards | Cards forced 260-320 px minimum columns; child list rows could not wrap | Single column under 640 px, rows wrap |
| 8 | Charts | Legend rows 20 px; comparison table 450 px wide at 375 | 44 px legend rows, table scrolls in its box; SVG already scales (`width:100%`) |
| 9 | `index.twig` | No doctype (quirks mode), no `lang` | `<!DOCTYPE html>` and `lang="en"` |
| 10 | Several templates | Inline `style=""` attributes (would break a strict `style-src` CSP) | Moved to classes in `wasted.css` (`form-inline`, `alerts-panel`, ...) |
| 11 | Header at 640 px | 48 px side padding wasted a quarter of the width | 16 px padding, wrapping header |

Not changed: the weekly report body and email share inline styles on purpose (mail clients need
them); credit links in the footer and links inside paragraphs get padding but stay inline text.
Known limit: the dashboard activity table and device-account tables scroll sideways rather than
stack, which keeps their forms intact.

Re-check after the fix: no page scrolls horizontally at 375 px (re-measured; the 768 px recheck was done before the last CSS additions and only for the Children tab fix). Footer credit links got padding but were not re-measured. `npm run test:frontend` guards the viewport, doctype, no-inline-style and the CSS rules (`tests/frontend/mobile.test.mjs`).
