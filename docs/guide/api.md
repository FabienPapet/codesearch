# API

All JSON endpoints return a normalized envelope. Zoekt's Go structs use
Capitalized keys (`Result`, `FileMatches`, …); `ZoektClient::lowerKeys`
recursively lowercases every key on receipt, so the rest of the app (and your
integration) only ever sees lowercase keys.

## Routes

| Route | Description |
|---|---|
| `GET /api/search?q=…&num=50&ctx=0&format=json\|csv` | Search; optional download in normalized CSV or JSON format |
| `GET /api/repos` | Indexed repositories (Zoekt stats) |
| `GET /api/browse?provider=github\|gitlab&q=…` | GitHub/GitLab exploration (requires a token for private repos) |
| `POST /api/repos` | Add a repository + index it (requires `X-API-Key`, see [API Keys](/guide/api-keys)) |
| `DELETE /api/repos/{name}` | Remove a repository (requires `X-API-Key`, see [API Keys](/guide/api-keys)) |
| `POST /webhook/github` | GitHub webhook → auto re-index (HMAC signature, see [Webhooks](/guide/webhooks)) |
| `POST /webhook/gitlab` | GitLab webhook → auto re-index (token, see [Webhooks](/guide/webhooks)) |
| `GET /healthz` | Liveness probe (app + zoekt state) |
| `GET /file?repo=…&path=…&line=…` | File viewer (from the index, falls back to the clone) |
| `GET /file/raw?repo=…&path=…` | Raw file content |

## Search

```bash
curl 'http://127.0.0.1:8080/api/search?q=repo:demo%20TokenPool&num=50&ctx=0'
```

```json
{
  "ok": true,
  "error": null,
  "q": "repo:demo TokenPool",
  "data": {
    "stats": { "reply": { "stat": [{ "repo": "demo", "count": 12 }] } },
    "repos": [ { "repo": { "name": "demo", "branches": [{ "name": "main" }] } } ],
    "sha": { "repo": { "name": "demo", "sha": ["abc123"] } },
    "files": [ { "name": "src/Service/TokenPool.php", "repo": "demo", "language": "php" } ],
    "matchcount": 12,
    "content": []
  }
}
```

Parameters:

| Param | Default | Notes |
|---|---|---|
| `q` | — | **Required.** Zoekt query (see [Query Syntax](/guide/query-syntax)) |
| `num` | `50` | Max results (clamped to 1–200) |
| `ctx` | `0` | Lines of context around each match (clamped to 0–10) |
| `format` | raw JSON | `json` or `csv` exports the normalized matches as a download |

Errors return HTTP 400 (missing `q` or unsupported `format`) or 502 with
`{"ok": false, "error": "…"}` when Zoekt is unreachable or returns an invalid
response.

### Download results

Choose `format=csv` or `format=json` on `/api/search`. Both responses include a
`Content-Disposition: attachment` header and contain one row per match with
`repo`, `file`, `line` and `text` fields. CSV uses the header
`repo,file,line,content` and RFC 4180 quoting. JSON returns an envelope with
`ok`, `query`, `match_count` and `results`. Without `format`, the raw Zoekt
response is unchanged.

```bash
curl -OJ 'http://127.0.0.1:8080/api/search?q=TokenPool&format=csv'
curl 'http://127.0.0.1:8080/api/search?q=TokenPool&format=json'
```

## Repositories

```bash
curl http://127.0.0.1:8080/api/repos
```

```json
{
  "ok": true,
  "repos": [
    {
      "name": "demo",
      "indexTimestamp": 1766452800,
      "indexError": null,
      "branch": "main"
    }
  ]
}
```

Returns the indexed repositories with Zoekt stats (index timestamp, errors).

## Browse (GitHub / GitLab)

Powers the "add a repository" form; searches repositories on a provider.

```bash
curl 'http://127.0.0.1:8080/api/browse?provider=github&q=zoekt'
```

```json
{
  "ok": true,
  "provider": "github",
  "items": [
    {
      "name": "zoekt",
      "full_name": "sourcegraph/zoekt",
      "url": "https://github.com/sourcegraph/zoekt.git",
      "description": "Zoekt, a fast GitHub-like code search engine",
      "stars": 6000
    }
  ]
}
```

- `provider` is `github` or `gitlab` (self-hosted instances via `GITLAB_URL`).
- An empty `q` falls back to a sensible default (e.g. `stars:>=1000` on GitHub).
- Authentication uses the [token pool](/guide/configuration#token-pool-configtokenphp-v020)
  with retry/failover on 403/429.

## Health

```bash
curl http://127.0.0.1:8080/healthz
```

```json
{
  "ok": true,
  "zoekt": { "ok": true }
}
```

Liveness probe reporting both the app and the Zoekt webserver state. Used by
Kubernetes probes and `docker compose` health checks.

## File viewer & raw content

```bash
curl 'http://127.0.0.1:8080/file?repo=demo&path=src/Service/TokenPool.php&line=109'
curl 'http://127.0.0.1:8080/file/raw?repo=demo&path=src/Service/TokenPool.php'
```

- `/file` renders a file with syntax highlighting; content is read from the Zoekt
  index when available, falling back to the on-disk shallow clone.
- `/file/raw` returns the raw bytes of a file (used by the viewer and for download).

## MCP server

The same capabilities are exposed to AI assistants over MCP (stdio): search,
file reading, repo management. See the [MCP guide](/guide/mcp).
