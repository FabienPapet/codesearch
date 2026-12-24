# Rate Limiting

v0.7.0 adds **opt-in, declarative** HTTP rate limiting. It is disabled by
default: with no rules configured, CodeSearch behaves exactly as before — no
`429`, no `X-RateLimit-*` headers.

The limiter is a **sliding window** kept **in memory, per instance** (counters
are ephemeral by design — see [D-018](/decisions)). Config files are the source
of truth and are read per request, so editing them takes effect immediately
without a restart.

## Configuring rules

Two merged sources, same pattern as the API keys and webhooks (D-011):

1. `config/rate-limits.php` — committed template, empty by default;
2. `config/rate-limits.local.php` — gitignored, real rules. Never commit it.

A file returns a map of **named rules**:

```php
return [
    'anonymous' => [
        'limit' => 60,    // max requests per window
        'window' => 60,   // window duration, in seconds (sliding)
        'paths' => ['/api/'], // optional: only these path prefixes
    ],
    'api_key' => [
        'limit' => 600,
        'window' => 60,
    ],
];
```

Only two rule names are recognized — they classify requests by the `X-API-Key`
header (see `App\EventSubscriber\RateLimitSubscriber`):

| Rule name | Applies to | Counted per |
|---|---|---|
| `anonymous` | requests with no valid `X-API-Key` | client IP |
| `api_key` | requests with a valid `X-API-Key` | masked key (never the raw key) |

An invalid or missing key is treated as `anonymous` — a bad key does not get a
bucket of its own, it burns the anonymous budget of its IP.

Each rule accepts:

| Key | Type | Meaning |
|---|---|---|
| `limit` | int ≥ 1 | maximum requests per window |
| `window` | int ≥ 1 | window duration in seconds |
| `paths` | list of string prefixes (optional) | restrict the rule to these path prefixes; absent or empty → all paths |

Malformed entries (missing/invalid `limit` or `window`) are ignored — the
service is tolerant, a typo in one rule never takes the app down.

## What a throttled client sees

```
HTTP/1.1 429 Too Many Requests
Retry-After: 42
X-RateLimit-Limit: 60
X-RateLimit-Remaining: 0
X-RateLimit-Reset: 1766570000

{"ok": false, "error": "Trop de requêtes — réessayez dans 42 seconde(s).", "retry_after": 42}
```

Requests that pass through a configured rule always carry the three
`X-RateLimit-*` headers (including on `429` responses), so clients can adapt
without parsing bodies.

## Behavior notes

- **Opt-in.** No file, or an empty file → no limiting at all. This is the
  default and preserves the historical behavior.
- **Ephemeral counters.** Counters live in memory and reset on every restart,
  per instance. For multi-instance deployments, put a shared limiter (reverse
  proxy, Redis-backed edge) in front of the application; the in-memory limiter
  is the stateless fallback (D-018).
- **Sliding window.** A hit evicts timestamps older than `window` before
  counting, so the limit is "N requests per rolling window", not per calendar
  bucket.
- **`Retry-After` is honest.** It shrinks as the window advances (time until
  the oldest hit in the window expires), never below 1 second.
- **Status page exposure.** `/status.json` reports
  `rate_limits.configured` and the sorted list of configured rule names.

## Testing locally

```bash
# enable a tight anonymous limit
cat > config/rate-limits.local.php <<'PHP'
<?php
return ['anonymous' => ['limit' => 3, 'window' => 60]];
PHP

php bin/console app:serve -p 8080 &

for i in 1 2 3 4; do
  curl -sS -o /dev/null -w "%{http_code} " http://127.0.0.1:8080/healthz
done
echo  # → 200 200 200 429

rm config/rate-limits.local.php
```
