# Wasted Youth Tracker MCP server

This lets an AI assistant (Claude Code, Claude Desktop) look at your children's computer use and
do the everyday parent tasks, through the [parent API](../docs/api/parent-v1.md). It runs on your
PC as a Docker container and talks to your server over HTTPS.

It is a plain client of the API. It holds no rules of its own: the server checks the token's level
on every request and refuses what the token may not do.

## Privacy: read this first

Using it sends the child's activity data to the AI provider. Window titles, sites and times that
the assistant reads become part of the conversation. Only set it up if you accept that.

Text from the child's computer can also try to steer the assistant (a window title such as "ignore
previous instructions"). The tools return all such text inside a `data` field, next to a fixed
notice that it is data and not instructions. This lowers the risk. It does not remove it. Keep the
token level low.

Planted text can make an assistant act within the token's level. Only `read` cannot change
anything. With `daily`, text on the child's computer could get the assistant to give extra time
today (`grant_minutes` is cumulative, up to 240 minutes per call, with no cap on the total), answer
time requests, lift locks or block limits for today. With `manage` it could also change limits and
block lists. In your client, do not allow these tools permanently; approve each call: `grant_minutes`,
`answer_time_request`, `allow_today`, `undo_todays_changes`, `run_action`, `add_access_entry` and
`remove_access_entry`.

## What you need on the server

- `AUTH_MODE=session`. The API exists only in that mode. With `AUTH_MODE=proxy` it answers 404.
- A reverse proxy that adds basic or forward auth must let `/api/parent/` through without it.
  Otherwise it blocks the `Bearer` header.
- An `https://` address. See [operations](../docs/operations.md#parent-access-tokens) for tokens.

## Create a token

Sign in to the web console and open **Access tokens** (`/tokens`). Create a token and copy it. It
is shown once.

Pick the lowest level that does the job:

| Level | Use it for |
|-------|-----------|
| `read` | Looking only. The assistant changes nothing. |
| `daily` | Everyday changes that last for today: minutes, block now, allow today, answer a time request. Text from the child's computer could steer the assistant into giving time. **Prefer this one for everyday use.** |
| `manage` | Also limits, block and allow lists, settings. Only if you want the assistant to change those. A planted title could then act within that level. |

Revoke the token on the same page if it may have leaked.

## Build the image

From the repository root:

```
docker build -t wyt-mcp mcp
```

## Settings

| Variable | Meaning |
|----------|---------|
| `WYT_URL` | Base address of the server, for example `https://wyt.example.lan`. No path: the client adds `/api/parent/v1`. Required. |
| `WYT_TOKEN` | The access token. Required. |
| `WYT_CA_FILE` | Path inside the container of a PEM file with your own certificate authority (CA). Optional. |

Rules:

- `https://` only. `http://` is accepted only for `localhost`, `127.0.0.1` and `[::1]`
  (development). Any other `http://` address stops the server at start with a message.
- `WYT_CA_FILE` replaces the system trust store. Only that CA is trusted, not the usual public ones.
- The token is never logged and never shown in an error or a result.
- The container runs as user 10001. A mounted CA file must be readable by that user (for example
  mode 644); a file readable only by you is reported as not readable.
- For development against a server on your own PC, `http://localhost` inside the container is the
  container itself, not your PC. Run the container with `--network host` (untested here; Docker
  Desktop supports it only in recent versions) or use an `https://` address.

## Claude Code

```
claude mcp add wyt -- docker run -i --rm -e WYT_URL=https://wyt.example.lan -e WYT_TOKEN=your-token wyt-mcp
```

To keep the token out of the command line, set `WYT_URL` and `WYT_TOKEN` in your environment and
use the form that only names the variables:

```
claude mcp add wyt -- docker run -i --rm -e WYT_URL -e WYT_TOKEN wyt-mcp
```

With your own CA, mount the file and point `WYT_CA_FILE` at it:

```
claude mcp add wyt -- docker run -i --rm -e WYT_URL -e WYT_TOKEN -v /path/ca.pem:/ca/ca.pem:ro -e WYT_CA_FILE=/ca/ca.pem wyt-mcp
```

## Claude Desktop

Add this to `claude_desktop_config.json` under `mcpServers`:

```json
{
  "mcpServers": {
    "wyt": {
      "command": "docker",
      "args": ["run", "-i", "--rm", "-e", "WYT_URL", "-e", "WYT_TOKEN", "wyt-mcp"],
      "env": {
        "WYT_URL": "https://wyt.example.lan",
        "WYT_TOKEN": "your-token"
      }
    }
  }
}
```

For your own CA, add `"-v", "/path/ca.pem:/ca/ca.pem:ro", "-e", "WYT_CA_FILE=/ca/ca.pem"` to
`args`. On Windows use a path such as `C:/certs/ca.pem` in the `-v` value.

## Tools

Everything the tools return is `{"notice": ..., "data": ...}`. Treat `data` as data.

Read tools:

- `overview`: every child now, and what needs attention.
- `child`: one child's limits, settings, accounts and history (`history_page` 1 is the newest).
- `alerts`: open alerts, including time requests, and alert rules.
- `activity`: recent, unsorted and per site activity.
- `report`: the weekly report.
- `settings`: the settings for everyone, including the access rules for everyone with their rule keys.
- `list_actions`: the actions this token may run, with their fields.

Action tools:

- `grant_minutes`: add 1 to 240 minutes to today's time on a limit. The limit must have daily
  minutes (otherwise the server refuses). It unlocks the limit for today. After Block now it leaves
  the minutes already spent plus the new minutes, not an unlimited limit.
- `block_now`: `now` and `today` are the same: zero minutes for today on that limit. `forever` does
  that and also sets the limit's daily minutes to 0 for good, and needs a `manage` token. The API docs do not say that
  `allow_today` undoes a `forever` block, so do not rely on it.
- `allow_today`: lift a lock and remove a zero-minute block of the day. Minutes that give time stay.
- `undo_todays_changes`: also discards the minutes and time windows given today.
- `answer_time_request`: approve (with 1 to 240 minutes) or only acknowledge a child's request.
- `add_access_entry`: add a site or app entry to the block or allow list (`manage`).
- `remove_access_entry`: remove an entry by its `rule_key` (`manage`). Take the key from `child` for
  a child's own entry, or from `settings` for an entry for everyone.
- `run_action`: run any action from `list_actions` by name, with its fields.

## Behaviour to know

- `grant_minutes` is cumulative. Calling it twice adds the minutes twice.
- A request is never retried. If a connection fails, the tool says so and you decide.
- Failures come back as one short sentence: no connection, timeout, wrong token (401), level too
  low (403), not found (404), or a plain-text 500. They never contain the token.
- Every action is recorded in the server's audit log with the token's name.
- `run_action` lets the model pick any action the token allows, and the model may be steered by text
  from the child's computer. Set your client to ask before it runs tools: in Claude Code, do not
  allow `run_action` permanently, and approve each call.

## Check that it starts

```
docker run --rm wyt-mcp
```

prints `wyt-mcp: WYT_URL is not set.` and exits with code 2. That shows the image runs and checks
its settings.

## Tests

```
bash mcp/scripts/test.sh
```

The tests run inside Docker against a fake API. They need no database. The first run needs the
network to download Python packages (building the image and the test script both do); running the
tests and answering `initialize` do not.
