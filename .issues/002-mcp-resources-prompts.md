# MCP resources & prompts — expose indexed code as MCP resources and reusable prompts

**Epic.** MCP · **Label.** `enhancement` · **Suggested version.** 0.9.0

## Context

`McpServer` declares only `tools` capabilities; `resources/list` returns `-32601` (tested). Modern MCP clients increasingly surface **resources** (read-only context: files, directory listings, config) and **prompts** (parameterized templates users can invoke) alongside tools. With Zoekt already indexing the repos, the app can expose indexed content as resources and code-intelligence workflows as prompts — zero new infrastructure, fully stateless (resources are computed per request from the index/clones, D-002/D-014).

## Scope

### In

1. **Capabilities**: `initializeResult()` declares `resources: {}` and `prompts: {}` (still alongside `tools`).
2. **Resources** (all read-only, URIs `codesearch://` scheme):
   - `codesearch://repos` — list of indexed repos (name, provider, indexed state, file count/size) — reuse `repos` tool logic.
   - `codesearch://repo/{slug}/tree/{path}` — directory listing of a repo (name, type, size) built from the on-disk clone (`RepoManager` clone dir) or Zoekt file list; graceful degraded response when clone absent (Zoekt file list fallback, like `FileController`).
   - `codesearch://repo/{slug}/file/{path}` — raw file content (reuse `read_file`/`printFile` path).
   - `resources/list` (with optional `UriTemplate` entries where the path varies) + `resources/read` with per-URI error handling (`-32002` resource not found semantics → documented mapping to `isError`/JSON-RPC error).
   - Pagination via `cursor`/`nextCursor` on `resources/list` when repo count exceeds a threshold (e.g. 50) — first implementation of the cursor pattern (see also issue 004 for tool-result pagination).
3. **Prompts** (2–3 initial, French descriptions like existing tool descriptions):
   - `code_review` (args: `repo`, optional `path`) — template instructing the client to review changes/files of a repo, embedding the resource URIs to read.
   - `find_usage` (args: `symbol`) — template combining `sym:` search + definition lookup workflow.
   - `repo_onboarding` (args: `repo`) — summary/exploration template (tree → key files → README).
   - `prompts/list` + `prompts/get` returning proper `messages` arrays.
4. **Server notifications**: emit `notifications/resources/list_changed` + `notifications/tools/list_changed` after `add_repo`/`remove_repo` succeed (stdio transport: written to stdout after the tool response — spec allows server→client notifications on the same channel; HTTP stateless transport: not applicable, documented).
5. **Docs**: extend `docs/guide/mcp.md` (Resources/Prompts sections with URI tables and client examples), decision **D-020** (resources are computed per request — stateless; no resource subscriptions/`resources/subscribe`).

### Out

- Resource subscriptions, `resources/templates/list` dynamic templating beyond static `UriTemplate`s, completions, sampling, elicitation — future iterations.
- HTTP transport dependency — works on stdio only until issue 001 lands; code must not assume either transport.

## Acceptance criteria

- [ ] `initialize` advertises `tools`, `resources`, `prompts`.
- [ ] `resources/list` returns `codesearch://repos` + template entries; `resources/read` on an existing file fixture returns content; unknown file → structured error.
- [ ] `prompts/list` returns the 3 prompts; `prompts/get` with args returns well-formed messages.
- [ ] After `add_repo`, a `notifications/resources/list_changed` (and tools) notification line appears on stdout (stdio test).
- [ ] With Zoekt down: resources degrade gracefully (structured `isError`/error, never a crash); tests deterministic up **and** down.

## Tests

**Unit** (`McpServerTest`): capabilities declaration; `resources/list`/`read` happy path + not-found; `prompts/list`/`get` argument validation (missing arg → `-32602`); notification emission after add/remove; cursor pagination logic (pure function, injectable repo list).

**Functional** (`McpCommandTest` extended or new `McpResourcesTest`): real `app:mcp` process, `file://` git fixture (existing `makeGitFixture` pattern) + `ZOEKT_INDEX_BIN=/bin/true` trick; verify stdout lines are all valid JSON-RPC; Zoekt-down tolerance.

Plus the **shared open-source smoke test** from issue 001 (real repo fixture) reading a known file via `codesearch://repo/{slug}/file/README.md`.