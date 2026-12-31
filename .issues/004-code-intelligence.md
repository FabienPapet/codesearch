# Code intelligence — structured search results, symbols API, and file browsing

**Epic.** Code intelligence · **Label.** `enhancement` · **Suggested version.** 0.11.0

## Context

Today `/api/search` returns raw Zoekt JSON (lowercased keys, D-004) with no aggregation; `SearchFormatter` only flattens for the CLI; `/file` renders flat text; there is no way to browse a repo tree, list symbols, or jump from an occurrence to a definition — the building blocks any code-search product offers on top of raw text matching. Zoekt already provides the raw material: structured matches with fragments (`pre/match/post`), `stats.reply.stat` counts per repo, `sym:` queries backed by universal-ctags (installed in the Docker image but never exercised by the app), and the on-disk clones. All of this is computable **per request** — stateless (D-002/D-014).

## Scope

### In

1. **`GET /api/search` v2 shaping (additive, back-compat)** — new query param `format=structured` (default stays raw pass-through):
   - results grouped by repo → file, each match carrying `{repo, file, line, line_text, highlights: [{start, end, text}], context: [{line_no, text}]}` built from Zoekt fragments (positions computed from `pre`/`match`/`post` lengths — pure function, unit-testable);
   - per-repo counts from `stats.reply.stat` surfaced as `groups[].match_count`;
   - optional `group_limit`/`file_limit` caps (defaults generous) — first pagination-like control;
   - OpenAPI spec updated (new response schema under `format=structured`).
2. **Symbols API** — `GET /api/symbols?repo={slug}&q={pattern}`:
   - executes a Zoekt `sym:`-scoped search restricted to the repo, aggregates matches into symbol-like entries `{name, file, line, kind?}` (kind from heuristics on the line text — documented as heuristic, ctags kinds are not exposed by Zoekt's JSON);
   - `GET /api/definitions?repo={slug}&symbol={name}` — definition-oriented query (`sym:^{name}$` + `file:` filters) returning candidate definition locations; “go to definition” = client chains definitions + search.
   - both default-deny-free (public like search) and rate-limit-friendly (existing opt-in rules apply).
3. **Repo tree browsing** — `GET /api/tree?repo={slug}&path={dir}`:
   - listing from the on-disk clone when present (`scandir`, sizes, type, symlink flag), fallback to Zoekt file-list aggregation when clone absent (degraded but functional, mirrors `FileController` strategy);
   - path traversal hardened (`realpath` containment under the clone dir — security test mandatory);
   - `HEAD`-style metadata: current commit short SHA (reuse `GitManager::head`) + indexed state.
4. **File viewer enrichment** — `/file` gains (progressive, no breaking change): line anchors already exist; add “blame-ish” per-line hover metadata **only if cheap**: since clones are shallow (`--depth 1`), a full `git blame` is out — instead expose `GET /api/file-meta?repo=&path=` with size, line count, language guess (extension map, pure function), last commit SHA+date+author from the shallow clone (`git log -1 --format=...` — works on depth-1).
5. **CLI parity** — `app:search --format json` upgraded to emit the structured shape under a new `--structured` flag (table/csv unchanged); MCP `search` tool gains optional `format: structured` argument passed through (back-compat: default unchanged).
6. **Docs**: `docs/guide/api.md` extended (structured format, symbols, definitions, tree, file-meta sections with curl examples), new `docs/guide/code-intelligence.md` explaining the “chain the endpoints” workflows (go-to-definition, find-references-ish), decision **D-022** (heuristics documented: symbol kinds, language guess; shallow-clone limitation for history).

### Out (deliberate)

- Full git history/blame (requires un-shallowing clones — conflicts with disk budget; revisit as opt-in `deep_clone` config later).
- Cross-repo semantic “find references” beyond text+sym matching (no LSP server).
- Search-within-revision (SHA-pinned search) — Zoekt indexes default branch only in current pipeline; separate future issue if demanded.

## Acceptance criteria

- [ ] `format=structured` groups results, highlights offsets sum correctly (property-style unit tests on fragment math), per-repo counts match `stats`.
- [ ] Default `/api/search` response byte-comparable to today (back-compat regression test).
- [ ] `/api/symbols` and `/api/definitions` return aggregated entries on a fixture repo containing known functions; Zoekt down → structured 502 like search (never 500).
- [ ] `/api/tree` lists fixture dirs; `path=../../etc` style traversal → 400; clone absent → Zoekt fallback or documented degraded response.
- [ ] `/api/file-meta` returns size/lines/language/last-commit on fixture; missing file → 404 JSON.
- [ ] `app:search --structured` and MCP `search(format=structured)` produce the same grouped shape as the API.

## Tests

**Unit**: fragment→highlight offset math (table-driven, including unicode lines, CRLF, empty fragments); grouping/aggregation from synthetic Zoekt payloads; language-guess map; tree path containment helper; `SearchFormatter` structured variant.

**Functional**: API tests with `MockHttpClient` Zoekt stubs (rich payloads) + `KernelTestCase` tree/file-meta tests against **real `file://` git fixtures** (extend `makeGitFixture` with nested dirs + a second commit — still offline); Zoekt-down determinism (D-006).

**Open-source repo smoke test** (shared CI job from issue 001): clone a small real repo (e.g. a repo with clear directory structure), then assert `/api/tree` root listing, `/api/search?format=structured` on a known string, `/api/symbols` on a known function name — the first tests exercising **real-world code shape** rather than synthetic fixtures.