# API Keys

By default the write API is **disabled**: `POST /api/repos` and
`DELETE /api/repos/{name}` answer `403` until at least one API key is
configured. This is the default-deny principle applied to writes — reading
(`GET /api/repos`, search, browse, …) stays public, writing requires a key.

## Endpoints

| Route | Description |
|---|---|
| `POST /api/repos` | Add a repository (`{"url": "…"}`) and index it synchronously |
| `DELETE /api/repos/{name}` | Remove a repository (config entry + clone + index shards) |

Both mirror the MCP `add_repo` / `remove_repo` tools exactly — same service
(`App\Service\RepoWriter`), same validation, same messages.

## Configuring keys

Two merged sources, same pattern as the token pool (D-011):

1. `config/api-keys.php` — committed template, empty by default:

   ```php
   return [
       'ck_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
   ];
   ```

2. `config/api-keys.local.php` — gitignored, real keys. Never commit it.

Or environment variables (container / CI friendly):

| Variable | Format |
|---|---|
| `CODESEARCH_API_KEYS` | comma-separated list of keys |
| `CODESEARCH_API_KEY` | single key |

All sources are merged and de-duplicated. The write API is enabled as soon as
**any** source provides at least one non-empty key.

## Authentication

Every write request must carry the key in the `X-API-Key` header:

```bash
curl -sS -X POST http://127.0.0.1:8080/api/repos \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: ck_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' \
  -d '{"url":"https://github.com/o/r.git"}'
```

| Situation | Status | Body |
|---|---|---|
| No key configured at all | `403` | `{"ok": false, "error": "API d'écriture désactivée : aucune clé configurée (…)"}` |
| Missing `X-API-Key` header | `401` | `{"ok": false, "error": "en-tête X-API-Key requis"}` |
| Wrong key | `401` | `{"ok": false, "error": "clé API invalide"}` (key logged masked, e.g. `…cdef`) |
| Invalid repository URL | `400` | `{"ok": false, "error": "URL invalide : …"}` |
| Indexing failed (Zoekt down, …) | `502` | `{"ok": false, "error": "…"}` |
| `DELETE` on unknown repository | `404` | `{"ok": false, "error": "Depot inconnu : …"}` |

Key comparison is constant-time (`hash_equals`) against every configured key.
The key itself is **never logged** — only its masked form (last 4 characters),
same convention as `app:doctor`.

## POST /api/repos

Body: `{"url": "<repository url>"}`. Accepted URL formats are the same as
everywhere else in the app: `https://…`, `git@host:org/repo.git`,
`ssh://…` and `file://…` (local paths, useful for testing).

The repository is added to `config/repos.local.php` (gitignored, merged with
`config/repos.php`), cloned and indexed synchronously. Response:

```json
{
  "ok": true,
  "configured": true,
  "indexed": true,
  "slug": "github-com-o-r"
}
```

`indexed: false` (with HTTP `200`) means the repository is configured but the
index step failed — the error message says why (e.g. Zoekt unreachable).

## DELETE /api/repos/{name}

Removes the repository by slug: config entry, on-disk clone and Zoekt index
shards. Response:

```json
{
  "ok": true,
  "removed": "github-com-o-r"
}
```

Removing an unknown repository answers `404`.

## Security notes

- **Default deny.** With zero keys configured, both endpoints answer `403` —
  there is no way to accidentally expose an unauthenticated write API.
- **Reads stay public.** `GET /api/repos` and the search/browse API are
  unaffected: keys gate writes only.
- **Keys are secrets.** Store them in `config/api-keys.local.php` or the
  environment, never in the committed template. Rotate by editing the config
  (the file is read per request — no restart needed in dev; in production,
  reload the container).
- **Stateless.** Keys live in config files / env like everything else; deleting
  the file deletes the feature (D-014).
