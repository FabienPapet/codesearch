# CodeSearch

[![CI](https://github.com/FabienPapet/codesearch/actions/workflows/ci.yml/badge.svg)](https://github.com/FabienPapet/codesearch/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![Release](https://img.shields.io/github/v/release/FabienPapet/codesearch)](https://github.com/FabienPapet/codesearch/releases)

> 🔮 **This repo is 100% vibecoded with Qwen4 (self-hosted).**

Self-hosted code search engine — a [Sourcebot](https://sourcebot.dev) equivalent — built on
**Zoekt** (the code search engine behind Sourcegraph) with a hand-made **Symfony 8.2 / PHP 8.6** frontend.

- **Search**: text, regex, `repo:` / `file:` / `lang:` / `sym:` / `branch:` filters, negation, booleans.
- **Repositories**: GitHub, GitLab, or any git repo (https/git/ssh/file URL).
- **Stateless**: the config (`config/repos.php`) is the source of truth; `data/` (index + clones) is a
  disposable build artifact that `make rebuild` recreates from scratch, no cache.
- **Developer experience**: terminal search (`app:search`, grep-like exit codes), OpenAPI 3.1 spec +
  Redoc docs page, shields-style SVG badges, MCP server, Prometheus metrics.
- **Deployment**: local (PHP), Docker Compose, or **Kubernetes in sidecar pattern** (Zoekt in a
  sibling container of the pod, shared index volume, hot reload).

**Documentation:** the full docs site lives in [`docs/`](docs/) (VitePress) — run `make docs-dev`
locally, or see the [GitHub Pages site](https://fabienpapet.github.io/codesearch/). Architecture
decisions: [docs/decisions.md](docs/decisions.md).

## Architecture

```
┌────────────────────────────── K8s Pod ───────────────────────────────┐
│                                                                     │
│  ┌── "app" container ──────────┐   ┌── "zoekt" container ────┐     │
│  │ Symfony 8.2 (PHP 8.6)      │   │ zoekt-webserver :6070    │     │
│  │  • web UI (Twig)            │   │  • /search?format=json   │     │
│  │  • app:build / app:sync     │   │  • /print (raw files)    │     │
│  │  • git clones + indexing     │   │  • fsnotify watcher       │     │
│  └───────────────┬──────────────┘   └───────────┬───────────────┘     │
│                  │ writes shards                  │ hot-reloads them
│                  ▼                                 ▼               │
│            emptyDir volume "data" (/app/data ⇄ /data)               │
│            ├── zoekt-index/   (Zoekt shards)                        │
│            ├── repos/         (shallow git clones)                    │
│            └── build-info.json                                        │
└─────────────────────────────────────────────────────────────────────────┘
```

Locally / in Docker Compose, a single container: `app:serve` launches `zoekt-webserver` as a child
process (`ZOEKT_SPAWN=1`). In K8s, the sidecar runs separately (`ZOEKT_SPAWN=0`) and the app reaches
it via `127.0.0.1:6070` (pod network).

## Quick start

### Prerequisites

- PHP ≥ 8.4 (8.6 tested), Composer, git
- Zoekt binaries: `go install github.com/sourcegraph/zoekt/cmd/zoekt-webserver@latest` and
  `.../zoekt-git-index@latest` (installed in `~/go/bin`, found automatically)
- For symbol search `sym:`: `brew install ctags` (or `universal-ctags` on Debian/Ubuntu —
  macOS's BSD ctags indexes very few languages)

### Local

```bash
make install          # composer install
# edit config/repos.php (or add repos via the /repos web UI)
make build            # clone + Zoekt indexing (incremental)
make dev              # http://127.0.0.1:8080  (zoekt-webserver spawned as child)
```

### Docker Compose

```bash
make docker-build
make docker-up        # http://localhost:8080
```

### Kubernetes (sidecar)

```bash
make docker-build                      # codesearch:latest image (push to your registry)
# edit deploy/k8s/configmap-repos.yaml (repos to index)
# create secrets if private repos:
kubectl create secret generic codesearch-secrets \
  --from-literal=GITHUB_TOKEN=ghp_xxx --from-literal=GITLAB_TOKEN=glpat-xxx
make k8s-deploy
kubectl port-forward svc/codesearch 8080:80   # then http://localhost:8080
```

The `emptyDir` volume is shared between the two containers: the app writes shards to `/app/data/zoekt-index`,
the `zoekt-webserver` sidecar detects them hot (fsnotify) — **no sidecar restart needed**.
On pod startup (empty volume), `app:build` runs automatically (`AUTOBUILD=1`).

## Query syntax (Zoekt)

| Query | Effect |
|---|---|
| `pattern` | literal text (case-insensitive by default) |
| `regex:pattern.*` | regular expression (Go syntax) |
| `repo:name`, `repo:a\|b` | restrict to one or several repos |
| `file:*.go`, `f:test` | file path (glob or substring) |
| `lang:php` | detected language |
| `sym:main` | symbol (requires universal-ctags) |
| `branch:main`, `b:dev` | indexed branch |
| `case:yes` | force case sensitivity |
| `-pattern` | negation |
| `a or b`, `( … )` | booleans |
| `"text with spaces"` | literal string |

## API

| Route | Description |
|---|---|
| `GET /api/search?q=…&num=50&ctx=0` | search (normalized JSON, lowercase keys) |
| `GET /api/repos` | indexed repositories (Zoekt stats) |
| `GET /api/browse?provider=github\|gitlab&q=…` | GitHub/GitLab exploration (requires a token) |
| `POST /api/repos`, `DELETE /api/repos/{name}` | write API (requires `X-API-Key`, default deny — see [API keys guide](docs/guide/api-keys.md)) |
| `POST /webhook/github`, `POST /webhook/gitlab` | inbound webhooks → auto re-index (default deny — see [Webhooks guide](docs/guide/webhooks.md)) |
| `GET /healthz` | liveness probe (app + zoekt state) |
| `GET /status`, `GET /status.json` | operational status (version, Zoekt probe, counts — see [Status guide](docs/guide/status.md)) |
| `GET /file?repo=…&path=…&line=…` | file viewer (from the index, falls back to the clone) |
| `GET /file/raw?repo=…&path=…` | raw file content |
| `GET /metrics` | Prometheus gauges (computed per request, no state) |
| `GET /opensearch.xml` | OpenSearch 1.1 descriptor → browser search engine |
| `GET /saved`, `GET /saved/{name}`, `GET /api/saved` | pinned queries from versionable config |
| `GET /widget`, `GET /widget/search?q=…` | embeddable search widget (plain HTML) |
| `GET /api/openapi.json` | OpenAPI 3.1 spec (`config/openapi.php`, versionable config) |
| `GET /api/doc` | interactive API documentation (Redoc, CDN — no build step) |
| `GET /badge.svg`, `GET /badge/{repo}.svg` | shields-style SVG badges (generated per request) |

CLI: `php bin/console app:search <query>` — Zoekt search in the terminal with
grep-like exit codes (0 = match, 1 = none, 2 = error) and table/json/csv
output; `php bin/console app:doctor` (Zoekt binaries, sidecar health, token
ping, repo reachability, `data/` writability).

## MCP server

The same capabilities are exposed to AI assistants over **MCP** (Model Context
Protocol, JSON-RPC 2.0 on stdio):

```bash
php bin/console app:mcp
```

7 tools: `search`, `repos`, `read_file`, `search_repos`, `add_repo`,
`remove_repo`, `health`. Plug it into Claude Desktop / Code (or any MCP
client) — see the [MCP guide](docs/guide/mcp.md).

## Automation

v0.6.0 keeps the index fresh without cron:

- **Inbound webhooks** — point a GitHub (`X-Hub-Signature-256` HMAC) or
  GitLab (`X-Gitlab-Token`) webhook at `POST /webhook/github` /
  `POST /webhook/gitlab`; every push to an indexed repository triggers a
  synchronous re-index. Default deny: unconfigured provider → 403. Secrets:
  `config/webhooks.php` / `WEBHOOK_<PROVIDER>_SECRET` /
  `WEBHOOK_<PROVIDER>_TOKEN`. See the [Webhooks guide](docs/guide/webhooks.md).
- **Write API** — `POST /api/repos` / `DELETE /api/repos/{name}` behind the
  `X-API-Key` header (default deny: no key configured → 403). Keys:
  `config/api-keys.php` / `CODESEARCH_API_KEYS` / `CODESEARCH_API_KEY`. See
  the [API keys guide](docs/guide/api-keys.md).

## Operations

v0.7.0 adds operational hardening, all opt-in or stateless:

- **Status page** — `GET /status` (HTML) / `GET /status.json`: live instance
  state (version, Zoekt probe, repo counts, feature configuration). Every
  response carries `X-CodeSearch-Version`. See the
  [Status guide](docs/guide/status.md).
- **Rate limiting** — declarative sliding-window limits (`anonymous` per IP,
  `api_key` per key), off by default: `config/rate-limits.php`. See the
  [Rate limiting guide](docs/guide/rate-limiting.md).
- **CORS** — declarative allowed origins, off by default:
  `config/cors.php`. See the [CORS guide](docs/guide/cors.md).

## Configuration

| Variable | Role | Default |
|---|---|---|
| `ZOEKT_ADDR` | address of the zoekt-webserver sidecar | `127.0.0.1:6070` |
| `ZOEKT_SPAWN` | `1`: app:serve spawns zoekt as child; `0`: external sidecar | `1` |
| `ZOEKT_INDEX_BIN` / `ZOEKT_WEBSERVER_BIN` | Zoekt binaries off PATH | `~/go/bin`, then PATH |
| `GITHUB_TOKEN` / `GITLAB_TOKEN` | access to private repos | — |
| `GITHUB_TOKENS` / `GITLAB_TOKENS` | **multiple** keys (CSV): round-robin pool, auto-failover on 403/429 rate limits | — |
| `GITLAB_URL` | self-hosted GitLab instance | `https://gitlab.com` |
| `WEBHOOK_GITHUB_SECRET` / `WEBHOOK_GITLAB_TOKEN` | inbound webhook secrets (default deny: unconfigured provider → 403) | — |
| `CODESEARCH_API_KEYS` / `CODESEARCH_API_KEY` | write API keys (`X-API-Key`; default deny: no key → 403) | — |
| `APP_HOST` / `APP_PORT` | web server | `127.0.0.1` / `8080` |
| `AUTOBUILD` | `1`: auto-build at startup if index empty | `1` |

Repositories are declared in **`config/repos.php`** (versioned file, source of truth). Repos added
via the web UI land in `config/repos.local.php` (gitignored). In K8s, the source of truth is the
`codesearch-repos` ConfigMap.

API keys can also be declared per provider type in **`config/tokens.php`** (gitignored, template in
`config/tokens.php.example`): a `[provider => [keys…]]` array, merged with the `<PROVIDER>_TOKENS`
/ `<PROVIDER>_TOKEN` env vars by `TokenPool` (round-robin, failover on 403/429). See
[docs/guide/configuration.md](docs/guide/configuration.md).

## Stateless by design

- No user state in a database: repos come from config files.
- `data/` (Zoekt index + git clones) is fully disposable: `make rebuild` recreates it from scratch.
- In K8s, the `emptyDir` volume is recreated at each pod; the index is rebuilt at startup.
- The Symfony cache (`var/cache`) is a compilation artifact, not business data.

## Development

```bash
make lint            # php -l + lint:twig + lint:container
make test            # unit + functional tests (PHPUnit)
make test-unit       # unit tests only
make test-functional # functional tests only
make build           # (re)index the repos from config/repos.php
make dev             # dev server (php -S + zoekt-webserver child)
make docs-install    # npm install (VitePress docs site)
make docs-dev        # docs dev server (http://localhost:5173)
make docs-build      # static docs build (docs/.vitepress/dist)
```

### Tests

- **Unit** (`tests/Unit`): pure logic — slugs/providers/auth URLs, Zoekt JSON normalization,
  round-robin token pool.
- **Functional** (`tests/Functional`): controllers via the kernel in `test` env, with full
  isolation (`var/data-test`, redirected local repos file — see `when@test` in `config/services.yaml`).
  Zoekt absent = the app degrades gracefully (this is tested).

### Releases (semver)

```bash
make release V=0.3.0   # tag v0.3.0 + push -> CI publishes GHCR + GitHub Release
```

The CI (`.github/workflows/ci.yml`): tests (PHP 8.4/8.6) → docs build (VitePress) → Docker build
(GHCR, semver tag + `latest`) → GitHub Release with notes extracted from the [CHANGELOG](CHANGELOG.md).
Architecture choices are documented in [docs/decisions.md](docs/decisions.md).
