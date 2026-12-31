# Documentation & testing — real-repo CI smoke suite, doc coverage audit, generated API reference

**Epic.** Docs & testing · **Label.** `testing`, `documentation` · **Suggested version.** 0.12.0

## Context

Two weak spots today:
1. **CI never tests against real code.** Every functional test builds synthetic `file://` fixtures (one README, 1–2 commits). Nothing proves the pipeline (clone → index → search → browse → MCP) works on a real open-source repository with real directory structures, languages, and edge cases (binary files, huge files, unicode paths, nested repos).
2. **Docs are manual and drift.** 22 VitePress guides are hand-written (D-010); the OpenAPI spec is a hand-maintained config file (D-015). No check ties docs to reality: a route can be added/removed without any doc test failing. The CHANGELOG even has a duplicated `## [0.3.0]` section (lines 35 and 51) — nobody noticed because nothing validates it.

## Scope

### In

1. **CI smoke suite against open-source repositories** — new workflow `.github/workflows/smoke.yml` (schedule nightly + `workflow_dispatch` + manual label on PRs):
   - matrix of 2–3 small, stable open-source repos (candidates: `octocat/Hello-World`, a tiny C repo, a tiny Go repo — chosen for size < few MB, license permissive);
   - steps: configure them in a test `repos.php` → `app:build` (real Zoekt binaries — the `docker` job already proves the image builds; smoke job runs `php:8.6-cli` + downloaded Zoekt release binaries or builds from source cache) → assert `GET /api/search` finds known strings, `/api/repos` lists them, `app:search` CLI exit codes, MCP `tools/call search` round-trip;
   - `continue-on-error: false` but **non-blocking for PRs** (runs on schedule/dispatch first; flip to required later);
   - no secrets needed (public repos; `GITHUB_TOKEN` not required for anonymous clone of small repos, rate-limited but nightly is fine).
2. **Integration test layer (local, offline)** — `tests/Integration/` suite (new phpunit suite in `phpunit.xml.dist`):
   - same assertions as the CI smoke suite but against a **vendored fixture repo**: a small open-source repo committed under `tests/_fixtures/` (MIT/BSD-licensed, ~100 KB, e.g. a subset of a well-known micro-repo) so integration tests exercise real code shape **without network** — D-006 “CI green without external dependency” preserved;
   - covers: index real tree (with `ZOEKT_INDEX_BIN=/bin/true` for the offline part + real binary when available via env), structured search on known symbols/strings, tree browsing on real directories, unicode filenames.
3. **Doc coverage tests** — `tests/Unit/Docs/DocCoverageTest.php`:
   - every route registered in the container appears in `config/openapi.php` (or in an explicit allowlist of non-OpenAPI surfaces: `/mcp` stdio note, webhooks, widget…) — fails on drift;
   - every `docs/guide/*.md` referenced from `docs/.vitepress/config.mts` sidebar exists (and vice versa);
   - every feature config file documented in `docs/guide/configuration.md` exists in `config/*.example` or is created by code (small reflection check on `ConfigDefinitions`);
   - **CHANGELOG lint**: unique version sections, semver order descending, `[Unreleased]` present, dates `YYYY-MM-DD` — fixes/flags the duplicated 0.3.0 entry (this issue also cleans it up).
4. **Generated API reference section** — keep D-015 (config-file spec, no generator) but add a **consistency guard**: `tests/Unit/Docs/OpenApiConsistencyTest.php` asserts `config/openapi.php` paths ⊇ router routes (same as 3 but with response-code spot checks for the main endpoints) and that `info.version` equals `AppVersion`/CHANGELOG latest (D-017 sync rule automated).
5. **Docs themselves**:
   - `docs/guide/testing.md` rewritten: document the three layers (Unit / Functional / Integration + smoke CI), how to run each locally, how fixtures work;
   - new `docs/guide/ci.md`: pipeline diagram (tests → static-analysis → docs → docker → release + smoke), how to add a smoke repo;
   - fix duplicated CHANGELOG section + reorder 0.3.0/0.4.0;
   - decision **D-023** (three-layer testing strategy incl. vendored fixture repo + non-blocking smoke CI; docs-are-tested policy).

### Out

- Auto-generating guides from code (doclets etc.) — against D-010 hand-written English docs; only *guards*, no generators.
- Replacing VitePress.
- Performance/load testing (separate future issue if wanted).

## Acceptance criteria

- [ ] `make test` runs Unit + Functional + Integration; integration suite passes offline in ~seconds with the vendored fixture.
- [ ] `smoke.yml` green on a manual dispatch against real GitHub repos; failure semantics documented.
- [ ] Doc-coverage tests fail when: a route is added without OpenAPI entry (temporarily, in a scratch test), a guide is orphaned, or CHANGELOG has duplicate versions — each guard has a dedicated unit test.
- [ ] CHANGELOG 0.3.0 duplication fixed; section order 0.7.0 → 0.1.0 descending.
- [ ] `docs/guide/testing.md` + `docs/guide/ci.md` published in the VitePress sidebar; `make docs-build` green in CI `docs` job.

## Tests

This issue **is** tests: the deliverables are test suites + guards + doc pages. Meta-acceptance: `make lint` (phpstan level 9 + rector dry-run) stays green on the new test code; `npx vitepress build docs` passes.