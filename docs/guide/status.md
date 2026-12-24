# Status Page

v0.7.0 adds an operational status page for the instance:

| Route | Format | Use |
|---|---|---|
| `GET /status` | HTML (French UI) | Human dashboard, linked from the main navigation |
| `GET /status.json` | JSON | Machine-readable health check (uptime probes, scripts) |

Both routes return the **same data**, computed live on every request — nothing
is persisted (see [D-014](/decisions)). The JSON body is exactly the data the
Twig template renders.

## JSON shape

```json
{
  "application": { "version": "0.7.0", "php": "8.6.1" },
  "zoekt": { "online": true, "address": "http://127.0.0.1:6070" },
  "repos": { "configured": 5, "indexed": 5 },
  "saved_searches": 3,
  "webhooks": { "configured": false },
  "api_keys": { "configured": false },
  "rate_limits": { "configured": false, "rules": [] },
  "cors": { "configured": false }
}
```

| Field | Meaning |
|---|---|
| `application.version` | `info.version` from `config/openapi.php` — the same string as the `X-CodeSearch-Version` response header and the OpenAPI spec |
| `application.php` | PHP runtime version |
| `zoekt.online` | `true` when the Zoekt sidecar answers its health probe |
| `zoekt.address` | configured `ZOEKT_ADDR` |
| `repos.configured` | repositories declared in `config/repos.php` (+ local variant) |
| `repos.indexed` | repositories known to Zoekt — **`null` when Zoekt is down**, never a misleading `0` (same convention as `/metrics`) |
| `saved_searches` | pinned queries from `config/saved-searches.php` |
| `webhooks.configured` | at least one provider secret/token configured |
| `api_keys.configured` | at least one write-API key configured |
| `rate_limits` | opt-in rate limiting state (see [Rate Limiting](/guide/rate-limiting)) |
| `cors` | opt-in CORS state (see [CORS](/guide/cors)) |

## Probing it

```bash
# uptime check: 200 + expected version
curl -fsS http://127.0.0.1:8080/status.json | jq -r '.application.version'

# alert when the search engine is down
curl -fsS http://127.0.0.1:8080/status.json | jq -e '.zoekt.online' >/dev/null \
  || echo "Zoekt is down" >&2
```

Every response also carries the `X-CodeSearch-Version` header (see below), so
a probe can verify the deployed version without parsing the body.

## X-CodeSearch-Version header

Since v0.7.0, **every** HTTP response (pages, API, badges, widget, webhooks…)
carries:

```
X-CodeSearch-Version: 0.7.0
```

The value comes from `App\Service\AppVersion`, whose single source of truth is
`info.version` in `config/openapi.php` — kept in sync with `CHANGELOG.md` at
each release. This makes version-skew debugging trivial behind a load balancer:
one header tells you exactly which build answered.
