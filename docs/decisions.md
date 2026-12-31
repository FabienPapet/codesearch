# Decision Log (lightweight ADRs)

Each entry: context → decision → consequences. Numbered, never deleted.

## D-001 — Stack: Symfony 8.2 + PHP 8.6, Zoekt as the engine

**Context.** Goal: a self-hosted equivalent of Sourcebot (code search over GitHub/GitLab repositories).
**Decision.** Custom frontend in Symfony (no Reverb/Sourcebot upstream: full control, French UI, no AGPL license). Search backend: Zoekt, a binary compiled from source (`go install github.com/sourcegraph/zoekt/cmd/...@latest`).
**Consequences.** No dependency on a third-party service; the Zoekt query syntax (`repo:`, `file:`, `sym:`, `regex:`) is exposed to the user as-is; updating Zoekt = recompiling the image.

## D-002 — Stateless app, `data/` is a build artifact

**Context.** A user database would add state to migrate and complicate deployment.
**Decision.** No database. Configuration (the repository list) lives in versionable PHP files (`config/repos.php` + gitignored `config/repos.local.php` written by the UI). The Zoekt index and git clones live in `data/`, entirely disposable: `make rebuild` reconstructs everything.
**Consequences.** Cold restart = rebuild (a few seconds for small repos); trivial horizontal scaling (no shared state beyond the index); config is the source of truth (GitOps-friendly).

## D-003 — Zoekt as a sidecar on Kubernetes

**Context.** Zoekt needs filesystem access to the index (shards); a remote service would require heavy shared (RWX) storage.
**Decision.** The K8s pod runs **two containers**: the PHP app and `zoekt-webserver` (same image, different command). The index is an `emptyDir` mounted in both (`/app/data` ⇄ `/data`). The app indexes (git clone + `zoekt-git-index`) then writes the shards; Zoekt detects them **hot** (fsnotify in `search.NewDirectorySearcherFast`) — no sidecar restart.
**Consequences.** No persistent volume needed; the latency of adding a shard is that of fsnotify (~instant); if the pod is recreated, the index is rebuilt (AUTOBUILD in the entrypoint).

## D-004 — Lowercase JSON normalization on the client side

**Context.** The zoekt-webserver JSON API serializes Go structs with Capitalized keys (`Result`, `FileMatches`, `FileName`…).
**Decision.** `ZoektClient::lowerKeys` recursively normalizes all keys to lowercase on receipt; the rest of the app only uses lowercase keys.
**Consequences.** A single adaptation point to the Go format; consistent Twig templates; if Zoekt changes a field name, only one file to fix.

## D-005 — Multi-token GitHub/GitLab (round-robin pool)

**Context.** GitHub API rate limits (60/h unauthenticated, 5000/h per token) and GitLab's penalize syncing long repository lists; several tokens divide the load.
**Decision.** `TokenPool`: `GITHUB_TOKENS` / `GITLAB_TOKENS` env vars (CSV lists) + `GITHUB_TOKEN` / `GITLAB_TOKEN` (single, back-compat). Round-robin per provider; `markFailed()` advances the cursor on 403/429. A repository entry can pin a specific token via `token_env` (takes priority over the pool).
**Consequences.** Faster sync, more resilient to rate limits; no key is ever logged (clone URLs with tokens are used in memory, never persisted).

## D-006 — Testing strategy

**Context.** CI without Zoekt available (no Go binary in CI for now): functional tests must pass even when zoekt-webserver is absent.
**Decision.** Unit tests for pure logic (slug/provider/authUrl, JSON normalization, TokenPool). Functional tests via `KernelTestCase` with `when@test` isolation (`app.data_dir` → `var/data-test`, local repos file → `var/repos.local-test.php`). `ZoektClient` tolerates unavailability (structured response instead of a raw exception) — explicitly tested.
**Consequences.** The PHP 8.4/8.6 CI matrix is green with no external dependency; full e2e (real Zoekt) is covered locally by `make build` + fixtures, and by the Docker CI job (image build that compiles Zoekt).

## D-007 — GitHub Actions CI: tests → Docker → Release

**Context.** A single workflow, semver via git tags.
**Decision.** `ci.yml`: `tests` job (PHP 8.4/8.6 matrix: php -l, lint:twig, lint:container, phpunit) → `docker` job (buildx + gha cache, push to GHCR on `v*` tags and `latest` on main) → `release` job (on `v*` tags: GitHub Release with notes extracted from the CHANGELOG). Local publication: `make release V=x.y.z` (tag signed locally without GPG via repo config, push → CI publishes).
**Consequences.** Semver enforced by `v*` tags; the CHANGELOG is the source of release notes; no extra secret needed (GHCR uses the runner's native `GITHUB_TOKEN`).

## D-008 — Sub-agents to keep context under 60k

**Context.** The user requires dispatching to sub-agents to limit the main session's context size.
**Decision.** Large code tasks (test suites, features) are dispatched via the `opencode run --auto` CLI (separate sessions, isolated context). The main session only orchestrates, runs automated verification (phpunit, lint, build) and publishes (git tag, gh release).
**Consequences.** Constant main-session context; each sub-agent must prove its delivery with a verification command before finishing.

## D-009 — Semver feature loop

**Context.** Request: loop over feature additions, stopping only on explicit order.
**Decision.** Each iteration = one minor version (0.2.0, 0.3.0, …) with: feature(s) → tests → automated validation (phpunit + lint + HTTP smoke) → commit → tag → release. The CHANGELOG is updated at each iteration.
**Consequences.** Readable history, rollback by tag, every feature ships tested.

---

Release history: see the [Changelog](/changelog).

## D-010 — English documentation + VitePress site

**Context.** The project targets a GitHub audience (FabienPapet/codesearch) and should be documented entirely in English; the previous docs were French-only markdown files with no site.
**Decision.** All documentation is written in English. A [VitePress](https://vitepress.dev) site lives under `docs/` (root = `docs/`): home hero page, a `/guide/` section (getting started, configuration, query syntax, API, deployment, testing, releases), the translated decision log (`docs/decisions.md`) and a changelog page. The site is built in CI (a dedicated `docs` job runs `npx vitepress build docs` and fails the build on error) and via `make docs-dev` / `make docs-build` locally. Dark mode by default, matching the app's appearance.
**Consequences.** Docs ship next to the code and are versioned with it; the CI job guarantees the site always builds; README links to the site; French content from the old README/decisions was translated, not deleted.

## D-011 — Per-provider key arrays in TokenPool (file + env merged)

**Context.** D-005 introduced multi-key pools via CSV env vars only. Keys then had to live in the environment, which is awkward for local development (exporting long CSV lists) and for git-friendly configuration; custom providers also had no documented key convention.
**Decision.** `TokenPool` now indexes keys by **provider type** with two merged sources: (1) a `config/tokens.php` file returning `[ provider => [key1, key2, …], ... ]` (gitignored, replaceable by a mounted secret in deployment, template in `config/tokens.php.example`); (2) env vars derived from the provider type — `<PROVIDER>_TOKENS` (CSV) and `<PROVIDER>_TOKEN` (single). File keys come first, env keys are appended, everything is trimmed and de-duplicated, cached per instance. Round-robin and `markFailed()` behavior are unchanged.
**Consequences.** Keys can be committed as an empty template and filled locally without touching the shell environment; custom providers (e.g. `GITEA_TOKENS`) work with zero code change; one documented structure covers github, gitlab and any custom type; the old `GITHUB_TOKEN` / `GITLAB_TOKEN` single-key form keeps working (back-compat).

## D-012 — Static analysis: PHPStan level 9 + Rector in CI

**Context.** The app grew quickly (vibecoded loop); type safety had to be enforced mechanically, not by review. Level 9 is PHPStan's highest practical level for this codebase (strict types on all parameters/returns/properties).
**Decision.** `phpstan/phpstan` at **level 9** (`phpstan.dist.neon`, paths `src` + `tests`) and `rector/rector` with prepared sets (dead code, code quality, coding style, type declarations). A dedicated CI job `static-analysis` runs `phpstan analyse` (GitHub error format) and `rector --dry-run` on every push/PR. `ignoreErrors` entries are used **only** for genuinely dynamic PHP values (`getenv()`, console options, `json_decode()`, `MockResponse`) and each entry is commented in the config. Composer scripts: `composer phpstan`, `composer rector`, `composer rector-dry`.
**Consequences.** Type errors are caught before runtime; Rector keeps the codebase on modern idioms; the ignore list is small, documented and reviewed whenever it grows.

## D-013 — MCP stdio server in the Symfony app

**Context.** AI assistants (Claude Desktop / Code, any MCP client) need programmatic access to the code search engine. An HTTP MCP transport would add a port, auth and deployment surface for a single-user, stateless tool.
**Decision.** `app:mcp` (src/Command/McpCommand.php) speaks **JSON-RPC 2.0 over stdio**: one request per line on stdin, one response per line on stdout, logs on stderr. The protocol dispatch lives in `App\Service\McpServer` (pure, kernel-free → unit-testable); the command boots the Symfony kernel and fetches the service from the container, reusing `ZoektClient` / `RepoManager` / `Indexer` / `TokenPool` as-is. Seven tools: `search`, `repos`, `read_file`, `search_repos`, `add_repo`, `remove_repo`, `health`. Tool failures return an MCP result with `isError: true`; JSON-RPC errors use the standard codes (-32700 / -32601 / -32602). Protocol version `2024-11-05`, serverInfo `codesearch/0.3.0`.
**Consequences.** Zero-config for MCP clients (`command: php, args: [bin/console, app:mcp]`); stdout stays a clean protocol channel; no new dependency, no new port; the tool surface mirrors the HTTP API 1:1.

## D-014 — v0.4.0 stateless power-ups: no server-side state, ever

**Context.** The app's core constraint (D-001/D-003) is statelessness: config files are the source of truth and `data/` is disposable. New features (monitoring, browser integration, diagnostics, saved queries, embedding) had to respect it — no database, no session store, no server-persisted counters.
**Decision.** Five features, all stateless by construction:
1. **`/metrics`** — Prometheus text format (0.0.4). Every gauge is computed **per request** from live state (repo count via `RepoManager`, Zoekt health/ready, index stats, build age). No counter registry, no persistence: a Prometheus scrape is just another stateless read.
2. **`/opensearch.xml`** — OpenSearch 1.1 descriptor generated per request, with the search template built from the **request's own host**, so one image works behind any domain without configuration.
3. **`app:doctor`** — read-only diagnostics (binaries, sidecar health, token ping with masked output, `git ls-remote` reachability, `data/` writability). Exit code 0 ⇔ no failing check; nothing is written.
4. **Saved searches** — `config/saved-searches.php` (+ optional gitignored `.local` variant): queries are **versionable config files**, like `repos.php`. `/saved`, `/saved/{name}` (302 → `/search?q=`) and `/api/saved` read them; deleting the file deletes the feature.
5. **Widget embed** — `/widget` + `/widget/search` are plain HTML (no JS, no cookies); `X-Frame-Options: SAMEORIGIN` is scoped to the widget routes only, so the rest of the app is unaffected.
**Consequences.** Every feature survives `rm -rf data/` and a redeploy; the whole surface is covered by unit/functional tests (99 total); Prometheus/OpenSearch integrations need zero CodeSearch-side configuration.

## D-015 — v0.5.0 developer experience: CLI search, OpenAPI 3.1, SVG badges (still stateless)

**Context.** The app had a web UI, an HTTP API, an MCP server and diagnostics, but no terminal-first search, no machine-readable API contract, and no way to advertise instance status from a README. All three had to respect the stateless constraint (D-001/D-014): config files as source of truth, nothing persisted server-side.
**Decision.** Three features, all stateless by construction:
1. **`app:search`** (src/Command/SearchCommand.php + src/Service/SearchFormatter.php) — Zoekt search in the terminal with **grep-like exit codes** (0 = match, 1 = no match, 2 = error: invalid options or Zoekt unreachable, French message on stderr). The Zoekt query is passed through mostly as-is; `--repo=SLUG` prepends `repo:`, `--case-sensitive` appends `case:yes`, and a top-level `or` is parenthesized when combined with `--repo` to preserve boolean priority. Three output formats: aligned table (terminal-width aware via `COLUMNS`, fallback 120), one-line JSON envelope, RFC 4180 CSV (header always present). Formatting is a pure static class → unit-tested without kernel or network.
2. **OpenAPI 3.1** — the spec is a hand-written **versionable config file** (`config/openapi.php`, read per request like `repos.php`), served at `GET /api/openapi.json`; `GET /api/doc` renders it with **Redoc loaded from a CDN** (unpkg) — no npm build step, no bundled assets, keeping the app stateless. The spec's `info.version` is kept in sync with `CHANGELOG.md`.
3. **SVG badges** — `GET /badge.svg` (configured repo count) and `GET /badge/{repo}.svg` (repo indexed: green / red / grey `unknown` when Zoekt is down). Generated per request, `Cache-Control: max-age=60`, **never 500**, every dynamic text escaped with `htmlspecialchars(ENT_QUOTES)` (tested with a `<script>` repo name).
**Consequences.** Scripts and CI get grep semantics for free; the API contract is a single versionable PHP array (no generator, no build); badges add zero third-party dependencies and track the instance live. 44 tests added (143 total); EN doc pages: CLI Search, OpenAPI, Badges.

## D-016 — v0.6.0 automation: inbound webhooks + authenticated write API (default deny, still stateless)

**Context.** Keeping the index fresh required manual `app:sync` runs or cron; adding/removing repositories required shell access or the MCP server. Both flows had to respect the stateless constraint (D-001/D-014): no queue, no database, no server-side state — config files remain the source of truth.
**Decision.** Two features, both default-deny:
1. **Inbound webhooks** — `POST /webhook/github` (HMAC-SHA256 over the raw body, `X-Hub-Signature-256`, verified with `hash_equals`) and `POST /webhook/gitlab` (`X-Gitlab-Token`, constant-time comparison). Secrets come from `config/webhooks.php` (+ gitignored `.local` variant) or env (`WEBHOOK_<PROVIDER>_SECRET` / `WEBHOOK_<PROVIDER>_TOKEN`) via the new `App\Service\WebhookConfig` service. **Default deny**: a provider with no configured secret answers `403` — an unauthenticated push is never processed. Only `push` events are acted on; everything else (and any push to a repository that is not configured) is acknowledged `200 {"ok":true,"ignored":true}` so providers neither retry nor reveal which repositories are indexed. A known repository triggers a **synchronous** re-index — the same logic as `app:sync --repo=SLUG` (fetch + hard reset + incremental index) — and the HTTP response waits for it (`502` on failure). No queue by design: a webhook-driven re-index is idempotent, so provider-side retries are harmless, and a queue would violate the stateless constraint.
2. **Write API** — `POST /api/repos` + `DELETE /api/repos/{name}`, authenticated by the `X-API-Key` header against `App\Service\ApiKeyPool` (`config/api-keys.php` + gitignored `.local` variant, env `CODESEARCH_API_KEYS` / `CODESEARCH_API_KEY`). **Default deny**: zero configured keys → `403`; missing/wrong key → `401` (the key is never logged, only masked, same convention as `app:doctor`). `GET /api/repos` stays public — keys gate writes only. The add/remove logic was extracted into `App\Service\RepoWriter`, now shared by the HTTP controllers and the MCP `add_repo`/`remove_repo` tools (single source of truth for validation and messages).
**Consequences.** Index freshness is push-driven with zero infrastructure; the whole automation surface is covered by unit + functional tests that are deterministic with Zoekt up **and** down (secrets via `putenv`, `file://` git fixtures, `ZOEKT_INDEX_BIN=/bin/true`); 48 tests added (191 total). The synchronous re-index trade-off is documented: large repositories may exceed provider webhook timeouts, and retries are safe because re-indexing is idempotent.

## D-017 — v0.7.0 operations: status page, version header, opt-in rate limiting + CORS (still stateless)

**Context.** The app had metrics (D-014), doctor and badges (D-015) but no single operational answer to "is this instance healthy, and which version is it?"; and the public HTTP surface had no protection against runaway clients (scrapers, misconfigured integrations) nor any way for a browser app on another origin to call the JSON API. All of it had to respect the stateless constraint (D-001/D-014): config files as source of truth, nothing persisted server-side.
**Decision.** Four features, all opt-in or stateless by construction:
1. **Status page** — `GET /status` (HTML, French UI, nav link) + `GET /status.json` (same data, JSON). Every field is recomputed per request from live state (Zoekt probe, repo counts, saved searches, webhook/key/rate-limit/CORS configuration). Indexed-repo count is `null` — never a misleading `0` — when Zoekt is down, same convention as `/metrics`.
2. **`X-CodeSearch-Version` header** on every response, sourced from a single place: `info.version` in `config/openapi.php` via the new `AppVersion` service (memoized per kernel). The OpenAPI spec, the status page and the header can never drift apart.
3. **Rate limiting** — declarative, opt-in (`config/rate-limits.php` + gitignored `.local`): named rules `anonymous` (per client IP) and `api_key` (per masked key, never the raw key), sliding window, optional per-path-prefix restriction. Over limit: `429` + `Retry-After` + JSON body; `X-RateLimit-Limit/-Remaining/-Reset` on every response passing a rule. No file → no limiting (historical behavior preserved). See D-018 for the counter storage.
4. **CORS** — declarative, opt-in (`config/cors.php` + `.local`): allowed origins (exact or `*`), preflight headers, credentials. The `OPTIONS` preflight is short-circuited in `kernel.request` (204, before the router — no rate limiting, no indexing); real requests get `Access-Control-Allow-Origin` echoed explicitly (never `*`, credentials-compatible) + `Vary: Origin`.
**Consequences.** One URL answers "is it up?"; version-skew debugging behind a load balancer is one header away; abuse protection is a config-file edit away, default-off so existing deployments are unaffected. 35 tests added (226 total), deterministic with Zoekt up **and** down; EN doc pages: Status, Rate Limiting, CORS.

## D-018 — In-memory ephemeral rate-limit counters (the stateless choice)

**Context.** Rate limiting normally implies shared state (Redis, a database, sticky sessions). The app's core constraint (D-001/D-002/D-014) is statelessness: config files are the source of truth, `data/` is disposable, any instance can be replaced at any time. A Redis-backed limiter would add infrastructure and a migration path the project deliberately avoids.
**Decision.** `App\Service\RateLimiter` keeps sliding-window counters **in memory only**, per instance: an array of timestamps keyed `rule\0identifier`, evicting entries older than the window on every hit. Counters reset on restart and are not shared between instances. The clock is injectable (Closure) so the window logic is unit-testable without sleeping. This is documented as a deliberate trade-off, not an oversight: for multi-instance deployments, put a shared limiter (reverse proxy, edge) in front of the application — the in-memory limiter is the stateless fallback, and a single-instance deployment (the documented default: one container, or a K8s pod with one app container) gets exact limiting for free.
**Consequences.** Zero infrastructure, zero state to migrate, restart-safe (a restart merely relaxes limits briefly); per-instance accuracy means N instances enforce N× the configured limit — acceptable for an opt-in protection against runaway clients, documented in `docs/guide/rate-limiting.md`; the alternative (shared counter store) remains a deployment-level concern, not an application one.

## D-019 â€” v0.8.0 MCP over HTTP: the stateless Streamable subset

**Context.** The MCP server (D-013) speaks stdio only, which reaches clients that can spawn a local process â€” not web-based agents, shared team servers or CI bots. D-013 rejected an HTTP transport because it would add a port, auth and deployment surface. That reasoning no longer holds entirely: the app already serves HTTP on 8080 (every deployment exposes it), so no new port appears; and the MCP spec's 2025-06-18 revision defines an HTTP transport ("Streamable HTTP") whose full form implies SSE streams and sessions â€” state the app must not keep (D-002/D-014).
**Decision.** Expose the same `McpServer` core on `POST /mcp` (`McpHttpController`), implementing only the stateless subset: one JSON-RPC request in, one `application/json` response out. No SSE stream (`GET /mcp` â†’ 405 + `Allow`), no `Mcp-Session-Id` session (`DELETE /mcp` â†’ 405), no batch (the spec removed it in 2025-06-18 â†’ JSON-RPC -32600; stdio keeps batches for back-compat). Protocol upgraded to `2025-06-18` on both transports: tools now carry `annotations` (`readOnlyHint`/`destructiveHint`). Auth mirrors the write API (D-016): dedicated key pool `McpHttpConfig` (`config/mcp-http.php` + gitignored `.local` variant, env `MCP_HTTP_KEYS`/`MCP_HTTP_KEY`), **default deny** â€” no key configured â†’ 403, missing/invalid `X-API-Key` â†’ 401, keys never logged (masked). Write-API keys and MCP keys are separate namespaces. Notifications answer 202 with no body; protocol errors travel inside HTTP 200 responses (JSON-RPC convention). The status page reports `mcp_http.configured`.
**Consequences.** Remote MCP clients reach the same 7 tools with zero new port and zero new infrastructure; the stateless invariant survives `rm -rf data/` and instance replacement (no session to lose â€” every request boots fresh service state). Trade-offs documented, not hidden: no serverâ†’client streaming means long operations (`add_repo` re-index) block the request like every other synchronous endpoint; clients that require sessions/SSE must front the app with a bridge or use stdio. 41 tests added (267 total), deterministic with Zoekt up **and** down; EN doc page: MCP over HTTP.
## D-021 — v0.10.0 OIDC SSO: the IdP is the identity store (no local users)

**Context.** The app had no user authentication at all (issue #3). Teams on a shared network want SSO: "only our members may search/index/add repos, and we want to know **who** did what". Every company already runs an identity provider (Keycloak, Authentik, cloud IdPs), so the app must speak the universal protocol. Tension with D-002 (no database): user accounts normally imply state to store and migrate.
**Decision.** Authentication delegates to **any OpenID Connect provider** via `symfony/security-bundle` (authorization code + PKCE for browsers; Bearer tokens for machines), with **no local user store** — the IdP is the source of truth for identity. The app keeps only: (1) an **ephemeral server-side session cookie** for the browser flow (same class of ephemeral state as the in-memory rate-limit counters, D-018 — a deliberate, documented trade-off, not a user database); (2) optional **versionable config files** for access rules (`config/oidc.php` providers, `config/auth.php` `require_login` + group/email allowlists, GitOps-friendly like `api-keys.php`). Client secrets live **exclusively** in the environment (`OIDC_<PROVIDER>_SECRET`). Default deny everywhere: no provider configured → `/login` explains, guarded routes 403, public search unaffected (back-compat, opt-in like D-017). The write API accepts `X-API-Key` (historic) **or** `Authorization: Bearer <OIDC access token>` verified against the provider (discovery + JWKS, read-only scope rule). Stateless audit: structured log lines (masked identities, never secrets/tokens).
**Consequences.** Zero user infrastructure, zero migration path; `rm -rf data/` still works; restart loses sessions (users re-authenticate — documented). Identity is verifiable without the app storing anything; access rules are GitOps-friendly. Trade-offs documented, not hidden: no local roles beyond allowlists (explicitly out of scope), no token refresh for long-lived API calls (v2), sessions are per-instance (multi-instance → shared session storage or sticky sessions at the edge). 13 functional tests with a **fake IdP** (no network, no real provider in CI) + unit tests for the pure authorization logic; EN doc page: OIDC SSO.
