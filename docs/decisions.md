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
