# Changelog

All notable changes to this project are documented here.
The format is inspired by [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

The canonical, always-up-to-date changelog lives in
[CHANGELOG.md](https://github.com/FabienPapet/codesearch/blob/main/CHANGELOG.md)
at the repository root — the content below is kept in sync with it.

## [Unreleased]

## [0.10.0] - 2026-12-31

### Added — "OIDC SSO" (human authentication + machine tokens, default deny — see D-021)
- **OpenID Connect SSO** (issue #3): `symfony/security-bundle` + `oidc_login` firewall (authorization code + PKCE). No local user store — **the IdP is the source of truth** (D-002/D-021): ephemeral session cookie for browsers, versionable access rules (`config/oidc.php` providers + `config/auth.php` `require_login`/`allow_groups`/`allow_emails`, gitignored `.local` patterns), client secret **exclusively** in the environment (`OIDC_<PROVIDER>_SECRET`).
- **Routes**: `/login` (provider chooser, or "SSO not configured" page), `/oidc/start` (flow start), `/oidc/callback` (code exchange + ID-token/userinfo verification), `/logout` (session destroy + optional RP-initiated logout).
- **Default deny everywhere**: no provider configured → `/login` explains, guarded routes 403, public search unaffected (back-compat, opt-in like D-017). `require_login: true` → redirect to `/login`; after login, allowed when group/email allowlists match, else 403.
- **Write API** now accepts `X-API-Key` (historic) **or** `Authorization: Bearer <OIDC access token>` verified against the provider (discovery + JWKS, iss/aud/exp/sub claims, read-only scope enforced). Default deny kept: no key AND no provider → 403; invalid/expired token → 401.
- **Stateless audit**: structured log lines (`audit` channel) for login/logout + write actions, masked identity (`key:…`/`oidc:<sub>`) — never a secret or token in clear.
- **Visibility**: `GET /status.json` exposes `oidc.configured` + `oidc.require_login`. OpenAPI 3.1 spec: `bearerAuth` scheme documented on write endpoints.
- 13 functional tests with a **fake IdP** (no network, no real provider in CI) + unit tests (OidcConfig, AuthConfig, AuthorizationService); EN doc page: OIDC SSO; decision D-021.

## [0.8.0] - 2026-12-31

### Added â€” "MCP over HTTP" (stateless transport, opt-in / default deny â€” see D-019)
- **`POST /mcp`**: the existing MCP server (same 7 tools, same `McpServer` core) is now exposed over HTTP for clients that cannot spawn a local process (web-based agents, shared team servers, CI bots). **Stateless** subset of the "Streamable HTTP" transport: one JSON-RPC 2.0 request in, one `application/json` response out; no SSE stream (`GET /mcp` â†’ 405 + `Allow`), no `Mcp-Session-Id` session (`DELETE /mcp` â†’ 405), no batching (removed by the 2025-06-18 spec â†’ JSON-RPC error -32600; stdio keeps batches for back-compat). Notifications answer 202 with no body; protocol errors travel inside HTTP 200 responses (JSON-RPC convention).
- **Opt-in auth / default deny** (same philosophy as the write API, D-016): dedicated key pool `McpHttpConfig` (`config/mcp-http.php` + gitignored `.local` variant, env `MCP_HTTP_KEYS` / `MCP_HTTP_KEY`), `X-API-Key` header. No key configured â†’ 403 (transport disabled); missing/invalid key â†’ 401; the key is never logged (masked). Write-API keys and MCP keys are separate namespaces.
- **MCP protocol upgraded to `2025-06-18`** on both transports: tools now carry `annotations` (`readOnlyHint` on search/repos/read_file/search_repos/health, `destructiveHint` on add_repo/remove_repo); `SERVER_VERSION` aligned with the app version (0.8.0).
- **Operational visibility**: `GET /status.json` exposes `mcp_http.configured`; the HTML status page shows "MCP HTTP transport: enabled/disabled". OpenAPI 3.1 spec updated (version 0.8.0, `/mcp` path, `mcp` tag, `apiKey` security scheme reused).
- 41 tests (267 total), deterministic with Zoekt up **and** down; EN doc page: MCP over HTTP; decision D-019.

## [0.7.0] - 2026-12-24

### Added — "operations & hardening" (still stateless, see D-017/D-018)
- **Status page**: `GET /status` (HTML, French UI, nav link) and `GET /status.json` (same data as JSON) — live state recomputed per request: app version, PHP, Zoekt probe (online/offline + address), configured/indexed repos (`null` rather than a misleading 0 when Zoekt is down), saved searches, webhooks/API keys configured (yes/no), rate-limit rules, CORS.
- **`X-CodeSearch-Version` header** on **every** HTTP response; single source of truth: `info.version` in `config/openapi.php` (`AppVersion` service), kept in sync with the changelog at each release.
- **Opt-in, declarative HTTP rate limiting**: `config/rate-limits.php` (+ gitignored `.local` variant) — named rules `anonymous` (per client IP) and `api_key` (per masked key), ephemeral in-memory sliding window (D-018), optional per-path-prefix restriction (`paths`). Over limit: 429 + `Retry-After` + JSON `{ok:false, error, retry_after}`; `X-RateLimit-Limit/-Remaining/-Reset` headers on every response passing through a rule. Opt-in: no file → no limiting (historical behavior).
- **Opt-in, declarative CORS**: `config/cors.php` (+ gitignored `.local` variant) — allowed origins (exact or `*`), preflight headers, credentials. `OPTIONS` preflight short-circuited to an immediate 204 (before the router); real requests: `Access-Control-Allow-Origin` always echoed explicitly (never `*`) + `Vary: Origin`.
- OpenAPI 3.1 spec updated (version 0.7.0, `/status` + `/status.json` paths, 429 response documented, version header described).
- 35 tests (226 total), deterministic with Zoekt up **and** down; EN doc pages: Status, Rate Limiting, CORS; decisions D-017 (status page + version header) and D-018 (in-memory rate limiting = stateless choice).

## [0.6.0] - 2026-12-23

### Added — "automation" (inbound webhooks + authenticated write API, default deny — still stateless, see D-016)
- **GitHub / GitLab webhooks → auto re-index**: `POST /webhook/github` (HMAC-SHA256 `X-Hub-Signature-256` signature verified over the raw body, `hash_equals`) and `POST /webhook/gitlab` (`X-Gitlab-Token` header, constant-time comparison). Secrets via `config/webhooks.php` (+ gitignored `.local` variant) or env `WEBHOOK_<PROVIDER>_SECRET` / `WEBHOOK_<PROVIDER>_TOKEN` (new `WebhookConfig` service). **Default deny**: unconfigured provider → 403; missing/invalid auth → 401; malformed JSON → 400; non-POST → 405. Only `push` events are acted on; unknown repo → 200 `{"ok":true,"ignored":true}` (reveals nothing); known repo → **synchronous** re-index (same logic as `app:sync --repo`, 502 on failure). No queue, by design.
- **Write API**: `POST /api/repos` (add + synchronous index) and `DELETE /api/repos/{name}` (remove config entry + clone + index shards), authenticated by the `X-API-Key` header (new `ApiKeyPool` service: `config/api-keys.php` + gitignored `.local` variant, env `CODESEARCH_API_KEYS` / `CODESEARCH_API_KEY`). **Default deny**: no key configured → 403; missing/wrong key → 401 (the key is never logged, only masked, same convention as `app:doctor`). `GET /api/repos` stays public. Add/remove logic extracted into `RepoWriter`, shared with the MCP `add_repo`/`remove_repo` tools.
- OpenAPI 3.1 spec updated (version 0.6.0, `automation` tag, `apiKey` security scheme, 4 new operations); `RepoManager::findByUrl()` (URL ↔ configured repo matching).
- 48 tests (191 total), deterministic with Zoekt up **and** down; EN doc pages: Webhooks, API Keys; decision D-016.

## [0.5.0] - 2026-12-23

### Added — "developer experience" (still stateless, see D-015)
- **`app:search`**: code search in the terminal (Zoekt) — table/json/csv formats, grep-like exit codes (0 = match, 1 = no match, 2 = error: invalid options or Zoekt unreachable), options `--repo`, `--num`, `--ctx`, `--format`, `--case-sensitive`. Docs: CLI Search guide.
- **OpenAPI 3.1 spec**: `config/openapi.php` (versionable config file, read per request) served at `GET /api/openapi.json` + interactive Redoc docs page (CDN, no npm build — stateless) at `GET /api/doc`.
- **Shields-style SVG badges**: `GET /badge.svg` (configured repos) and `GET /badge/{repo}.svg` (repo indexed: green/red, grey "unknown" when Zoekt is down) — generated per request, `Cache-Control: max-age=60`, dynamic text escaped (`htmlspecialchars` ENT_QUOTES), never a 500.
- 44 tests (143 total); EN doc pages: CLI Search, OpenAPI, Badges; decision D-015.

## [0.3.0] - 2026-12-23

### Added
- **MCP server** (`php bin/console app:mcp`): Model Context Protocol (JSON-RPC 2.0 over stdio) embedded in the Symfony app — 7 tools (`search`, `repos`, `read_file`, `search_repos`, `add_repo`, `remove_repo`, `health`) usable from Claude Desktop / Code and any MCP client. Docs: [MCP guide](/guide/mcp), decision D-013.
- Test coverage: unit tests for the JSON-RPC handler (kernel-free) + functional tests spawning the real `app:mcp` process (tolerates Zoekt being absent).

## [0.4.0] - 2026-12-23

### Added — "stateless power-ups" (no server-side state, see D-014)
- **`/metrics`**: Prometheus gauges (text format 0.0.4) computed per request — indexed repos, Zoekt health/ready, index stats, build age.
- **`/opensearch.xml`**: OpenSearch 1.1 descriptor generated per request (template based on the request host) → add CodeSearch as a browser search engine.
- **`app:doctor`**: one-command diagnostics — Zoekt binaries, sidecar health/ready, token pool ping (masked), `git ls-remote` reachability per repo, `data/` writability. Options `--skip-network`, `--timeout`.
- **Saved searches**: `config/saved-searches.php` (+ gitignored `.local` variant) = versionable pinned queries; pages `/saved`, `/saved/{name}` (302), API `/api/saved`.
- **Widget embed**: `/widget` + `/widget/search` as plain HTML (no JS/cookies), `X-Frame-Options: SAMEORIGIN` scoped to widget routes only.
- 42 tests (99 total); matching EN doc pages.

## [0.3.0] - 2026-12-23

### Added — MCP server
- **`app:mcp`**: built-in [Model Context Protocol](https://modelcontextprotocol.io) **stdio** server (JSON-RPC 2.0, protocol `2024-11-05`) — no extra port, no extra process, spawned on demand by the MCP client.
- 7 tools: `search`, `repos`, `read_file`, `search_repos`, `add_repo`, `remove_repo`, `health` (mirrors the HTTP API surface).
- Structured errors (`isError: true`) instead of crashes; logs on stderr only (stdout stays a clean protocol channel).
- Full EN docs: `docs/guide/mcp.md` + Claude Desktop/Code client config; ADR D-013.
- Unit tests (JSON-RPC handler in isolation) + functional tests (command + booted kernel).

## [0.2.0] - 2026-12-23

### Added
- PHPUnit test suite: unit tests (services) and functional tests (controllers, repos CRUD) with `when@test` isolation (data + local repos file redirected to `var/`).
- Support for **multiple GitHub/GitLab API keys**: `GITHUB_TOKENS` / `GITLAB_TOKENS` env vars (comma-separated lists) + `TokenPool` round-robin pool with automatic failover on 403/429 (rate limit).
- GitHub Actions CI: PHP 8.4/8.6 matrix (tests + lint), **static analysis job (PHPStan level 9 + Rector dry-run)**, Docker build, GHCR + GitHub Release publication on `v*` tags, VitePress docs job.
- MIT license.
- `make release V=x.y.z` target (semver tag + push, CI publishes the release).
- `docs/decisions.md`: architecture decision log (lightweight ADRs).
- English **VitePress documentation site** (`docs/`): full guide (getting started, configuration, query syntax, API, deployment, testing, releases) + decision log.
- README note: repo 100% vibecoded with Qwen4 (self-hosted).

### Changed
- `RepoManager` accepts an injectable "local" file (test isolation).
- `ZoektClient` tolerates zoekt-webserver being unavailable (structured response instead of an unhandled exception).
- `RepoManager::slugForUrl`/`providerForUrl`: scp-like format (`git@host:path`) and URL case handling.
- README and documentation translated to English.

## [0.1.0] - 2026-12-23

### Added
- Initial version: self-hosted code search engine (Sourcebot equivalent).
- [Zoekt](https://github.com/sourcegraph/zoekt) search backend (text + regex, repo/lang/path filters, sym:, file navigation with syntax highlighting).
- Custom Symfony 8.2 (PHP 8.6) frontend, dark UI.
- GitHub + GitLab integration: configurable repo list (`config/repos.php`), on-demand sync, per-repo tokens (`token_env`).
- Deployment: single multi-stage Docker image, Docker Compose, Kubernetes (Zoekt as a **sidecar** of the same pod, hot shard reload via fsnotify).
- Stateless app: `data/` (index + clones) is a disposable build artifact, rebuilt by `make rebuild`.

[Unreleased]: https://github.com/FabienPapet/codesearch/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.3.0
[0.2.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.2.0
[0.1.0]: https://github.com/FabienPapet/codesearch/releases/tag/v0.1.0
