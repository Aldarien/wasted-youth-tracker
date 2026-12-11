# Wasted Youth Tracker parent API, v1

The API for a parent's own tools, authenticated by access token. Today it has one request,
`GET /token`, to check a token. It is separate from the client API the PCs use ([`v1.md`](v1.md)).

## Conventions

- Base path `/api/parent/v1`.
- The API exists only with `AUTH_MODE=session`, because a token belongs to a parent login. With
  `AUTH_MODE=proxy` every address under it answers 404.
- Use `https://` addresses only. A token sent over plain HTTP is exposed before any redirect to
  HTTPS can happen.
- A reverse proxy that adds basic or forward auth must let `/api/parent/` through without it,
  otherwise it blocks the `Bearer` header.
- Responses are JSON, UTF-8. Timestamps are Unix epoch seconds (integer, UTC).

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

`GET /token` works with every level.

## Expiry

A token is valid for 30, 90 (preselected) or 365 days from its creation. It stops working when it
expires or is revoked. It cannot be extended: create a new one.

## `GET /token`

What the token in use is and may do.

```sh
curl -H "Authorization: Bearer $WYT_TOKEN" https://wyt.example.lan/api/parent/v1/token
```

```json
{"name": "Kitchen tablet", "level": "read", "expires_at": 1804636800}
```

## Errors

```json
{"error": {"code": "unauthorized", "message": "A valid access token is required."}}
```

| Status | `code` | When |
|--------|--------|------|
| 401 | `unauthorized` | the token is missing, unknown, expired or revoked (the answer does not say which) |
| 404 | `not_found` | no such address |
| 405 | `method_not_allowed` | wrong method; the `Allow` header lists the right ones |

Decide by `code`, not by `message`.
