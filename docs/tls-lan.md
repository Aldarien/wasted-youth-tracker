# HTTPS on a home network (Raspberry Pi / LAN)

The web UI has no login of its own yet and the Windows client sends credentials with every
request, so serve the app over HTTPS and put authentication in front of it. On a home
network you do not need a public certificate: a reverse proxy with a **local certificate
authority (CA)** is enough.

```
child PC / parent browser --HTTPS--> reverse proxy (TLS + basic auth) --HTTP--> nginx + php-fpm (the app)
```

## 1. App settings

In `server/.env` (or the process environment):

```
FORCE_HTTPS=true
```

With this set the app sends `Strict-Transport-Security` on HTTPS responses and redirects
plain HTTP to HTTPS with a `308` (so POST requests keep their body). `/health` and `/ready`
stay reachable over HTTP for probes.

The app recognises HTTPS either from the request itself or from the `X-Forwarded-Proto`
header that a TLS-terminating proxy sets. **Only expose the app through the proxy** (bind it
to localhost or a private Docker network). If clients could reach it directly they could
send a forged `X-Forwarded-Proto: https` header; the only effect is that their own
connection skips the redirect, but there is no reason to allow it.

## 2. Reverse proxy with a local CA (Caddy example)

Caddy creates and renews certificates from its own internal CA automatically.

```
# Caddyfile
wyt.home.arpa {
    tls internal
    basic_auth {
        parent <hash from: caddy hash-password>
    }
    reverse_proxy 127.0.0.1:8081
}
```

- `.home.arpa` is the name reserved for home networks. Make `wyt.home.arpa` resolve to the
  Pi, e.g. with a DNS entry in your router or a `hosts` file entry.
- Caddy sends `X-Forwarded-Proto` for you.
- The same basic-auth credentials go into the client's `wasted.ini` (`[server]` section).
  Use a separate, strong password and keep the server URL as `https://wyt.home.arpa`.

Any proxy works (nginx, Traefik). With nginx add `proxy_set_header X-Forwarded-Proto $scheme;`.

## 3. Trust the local CA on the devices

Browsers and the Windows client only accept the certificate if the CA is trusted.

1. Copy Caddy's root certificate (by default under
   `<caddy data dir>/pki/authorities/local/root.crt`; run `caddy trust` on the Pi for
   its own store).
2. On each Windows PC, including the child's PC: double-click the file, choose
   **Install Certificate**, **Local Machine**, store **Trusted Root Certification
   Authorities**.
3. On phones and other browsers used by parents: install the same CA through the OS
   certificate settings.

Alternative: [mkcert](https://github.com/FiloSottile/mkcert) creates a local CA and
certificates you can hand to nginx; install its root CA the same way.

Anyone who can install a CA on the child's PC could also intercept the traffic, so keep the
child's Windows account a standard (non-admin) user.

## 4. Check

```
curl -i https://wyt.home.arpa/health       # 200 {"status":"ok"}
curl -i http://wyt.home.arpa/              # 308 -> https://wyt.home.arpa/ (needs a proxy that forwards HTTP)
curl -sI https://wyt.home.arpa/ -u parent  # Strict-Transport-Security header present
```

## Notes

- Keep `FORCE_HTTPS=false` on a machine that only serves `http://localhost` for development.
- HSTS is sent with `max-age=31536000; includeSubDomains`. Browsers remember it for a year,
  so enable it only once HTTPS works.
- Planned: parent login and per-device signed requests (see `IMPROVEMENT-PLAN.md`) will remove
  the shared basic-auth password from the client.
