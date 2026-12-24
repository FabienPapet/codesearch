# CORS

v0.7.0 adds **opt-in, declarative** Cross-Origin Resource Sharing. It is
disabled by default: with no configuration, CodeSearch sends no
`Access-Control-*` headers at all — the historical behavior is preserved.

This is what lets a browser app hosted on another origin call the public JSON
API (`GET /api/search`, `GET /api/saved`, `GET /status.json`, …) directly.

## Configuring

Two merged sources, same pattern as the API keys, webhooks and rate limiting
(D-011):

1. `config/cors.php` — committed template, empty by default;
2. `config/cors.local.php` — gitignored, real values. Never commit it.

A file returns a flat map:

```php
return [
    'allowed_origins' => ['https://example.com'], // or ['*']
    'allowed_headers' => ['X-Foo', 'X-Bar'],
    'allow_credentials' => false,
];
```

| Key | Meaning |
|---|---|
| `allowed_origins` | list of exact origins (`scheme://host[:port]`, case-insensitive comparison) or `['*']` for any origin. An origin that is not listed receives **no** CORS headers. |
| `allowed_headers` | headers allowed in preflight. Absent/empty → the request's own `Access-Control-Request-Headers` is echoed back. |
| `allow_credentials` | `true` → `Access-Control-Allow-Credentials: true`. Browsers reject `*` combined with credentials — use explicit origins. |

Config files are read per request: editing them takes effect immediately, no
restart needed (stateless read pattern).

## What browsers see

**Preflight** — an `OPTIONS` request from an allowed origin is answered
immediately with `204 No Content`, before the router runs:

```
HTTP/1.1 204 No Content
Access-Control-Allow-Origin: https://example.com
Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS
Access-Control-Allow-Headers: X-Foo, X-Bar
Access-Control-Max-Age: 86400
Vary: Origin
```

(`Access-Control-Allow-Methods` echoes the request's
`Access-Control-Request-Method` when present.)

**Real requests** — a same-origin-less `GET`/`POST`/… from an allowed origin
gets, in addition to its normal response:

```
Access-Control-Allow-Origin: https://example.com
Vary: Origin
Access-Control-Allow-Credentials: true   (only when allow_credentials)
```

The allowed origin is **always echoed explicitly** — CodeSearch never answers
`Access-Control-Allow-Origin: *`, which keeps credentials support coherent.
Requests from unlisted origins (or no `Origin` header at all) receive no CORS
headers: the browser blocks them, the server stays unchanged.

## Behavior notes

- **Opt-in.** No file, or an empty file → no CORS headers anywhere.
- **Preflight never reaches the router.** The `OPTIONS` short-circuit happens
  in the `kernel.request` event, so a preflight costs one event dispatch, not
  a full request cycle — and never triggers rate limiting or indexing.
- **`Vary: Origin`** is set on every CORS response, so intermediate caches key
  on the origin.
- **Status page exposure.** `/status.json` reports `cors.configured`.

## Testing locally

```bash
cat > config/cors.local.php <<'PHP'
<?php
return ['allowed_origins' => ['https://example.com']];
PHP

php bin/console app:serve -p 8080 &

# preflight
curl -sS -o /dev/null -D - -X OPTIONS http://127.0.0.1:8080/api/search \
  -H 'Origin: https://example.com' \
  -H 'Access-Control-Request-Method: GET' | grep -i access-control

# real request
curl -sS -o /dev/null -D - 'http://127.0.0.1:8080/api/search?q=foo' \
  -H 'Origin: https://example.com' | grep -i access-control

rm config/cors.local.php
```
