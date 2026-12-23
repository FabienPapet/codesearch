# Webhooks

v0.6.0 turns CodeSearch into a target for repository automation: point a
GitHub or GitLab webhook at the instance and every push to an **already
indexed** repository triggers a synchronous re-index — fetch, hard reset and
incremental Zoekt indexing, the exact same logic as `app:sync --repo=SLUG`.

No queue, no database, no background worker: the HTTP response waits for the
re-index to finish (see decision [D-016](/decisions)). The whole feature is
stateless — secrets are config files, and a restart loses nothing.

## Endpoints

| Route | Auth header | Auth scheme |
|---|---|---|
| `POST /webhook/github` | `X-Hub-Signature-256: sha256=<hex>` | HMAC-SHA256 over the **raw** request body |
| `POST /webhook/gitlab` | `X-Gitlab-Token: <token>` | constant-time token comparison |

Both endpoints are **default deny**:

| Situation | Status | Body |
|---|---|---|
| Provider has no secret/token configured | `403` | `{"ok": false, "error": "webhook … non configuré (config/webhooks.php)"}` |
| Missing or invalid auth header | `401` | `{"ok": false, "error": "signature invalide (X-Hub-Signature-256)"}` / `"token invalide (X-Gitlab-Token)"` |
| Malformed JSON body | `400` | `{"ok": false, "error": "corps JSON invalide"}` |
| Non-POST method | `405` | Symfony's standard method-not-allowed page |
| Push event on an **unknown** repository | `200` | `{"ok": true, "ignored": true}` (logged at info level) |
| Push event on a **known** repository | `200` | `{"ok": true, "repo": "<slug>", "reindexed": true}` |
| Re-index failed (Zoekt down, clone unreachable…) | `502` | `{"ok": false, "error": "…"` |

Only `push` events are acted on. GitHub `ping`, GitLab `tag_push` /
`merge_request` and any other hook are acknowledged with `200 {"ok": true,
"ignored": true}` so the provider does not retry or disable the hook.

Unknown repositories get the same `200 ignored` answer as non-push events:
the endpoint never reveals which repositories are indexed.

## Configuring secrets

Two merged sources, same pattern as the token pool (D-011):

1. `config/webhooks.php` — committed template, empty by default:

   ```php
   return [
       'github' => [
           'secret' => 'hmac-shared-secret',
       ],
       'gitlab' => [
           'token' => 'gitlab-webhook-token',
       ],
   ];
   ```

2. `config/webhooks.local.php` — gitignored, real secrets. Never commit it.

Or environment variables (container / CI friendly):

| Variable | Provider |
|---|---|
| `WEBHOOK_GITHUB_SECRET` | GitHub (HMAC shared secret) |
| `WEBHOOK_GITLAB_TOKEN` | GitLab (webhook token) |

A provider is considered configured as soon as **any** source provides a
non-empty value; the first non-empty value wins (file template, then local
file, then env).

## GitHub setup

1. Repository → **Settings → Webhooks → Add webhook**.
2. Payload URL: `https://codesearch.example.com/webhook/github`.
3. Content type: `application/json`.
4. Secret: the same value as `WEBHOOK_GITHUB_SECRET` / `config/webhooks.php`.
5. Events: **Just the push event**.

GitHub signs every delivery with `X-Hub-Signature-256: sha256=<hex>` computed
over the raw body; CodeSearch verifies it with `hash_equals()` — timing-safe,
no parsing before verification.

## GitLab setup

1. Repository → **Settings → Webhooks**.
2. URL: `https://codesearch.example.com/webhook/gitlab`.
3. Secret token: the same value as `WEBHOOK_GITLAB_TOKEN`.
4. Trigger: **Push events** only.

GitLab echoes the secret token in the `X-Gitlab-Token` header; CodeSearch
compares it in constant time.

## Behavior notes

- **Synchronous re-index.** The webhook response waits for the full
  fetch + reset + index cycle. For very large repositories this can take a
  while; providers apply their own timeout (~10 s on GitHub) and will retry on
  failure. Re-indexing is idempotent, retries are harmless.
- **Only configured repositories are re-indexed.** The webhook matches the
  payload URL against the configured repository list (same normalization as
  `RepoManager::findByUrl`), so `https://github.com/o/r.git`,
  `git@github.com:o/r` and `ssh://git@github.com/o/r` all resolve to the same
  repository.
- **No new repository is ever created by a webhook.** Adding a repository
  stays a deliberate act: the web UI, `POST /api/repos` (see
  [API keys](/guide/api-keys)) or the MCP `add_repo` tool.
- **Failures are visible.** A failed re-index answers `502` with the underlying
  error and is logged; the provider's delivery log shows the same status.

## Testing locally

```bash
# start the app with a secret
WEBHOOK_GITHUB_SECRET=s3cret php bin/console app:serve -p 8080 &

# signed payload, exactly like GitHub sends it
BODY='{"repository":{"clone_url":"https://github.com/o/r.git"}}'
SIG="sha256=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac s3cret -hex | sed 's/.*= //')"
curl -sS -X POST http://127.0.0.1:8080/webhook/github \
  -H 'Content-Type: application/json' \
  -H "X-Hub-Signature-256: $SIG" \
  -d "$BODY"
```
