# MCP over Streamable HTTP — `POST /mcp` (JSON-RPC, stateless)

**Epic.** MCP · **Label.** `enhancement` · **Suggested version.** 0.8.0

## Context

The app already ships an MCP stdio server (`app:mcp` → `McpServer`, protocol `2024-11-05`, 7 tools — D-013). Stdio only reaches clients that can spawn a local process. Remote clients (web-based agents, shared team servers, CI bots) cannot use it without a bridge process. The HTTP MCP transport (“Streamable HTTP”, protocol `2025-03-26`) is how modern coding agents talk to remote search servers.

Constraint tension: D-013 rejected an HTTP transport because “it would add a port, auth and deployment surface”. Resolution: the app **already** serves HTTP on 8080 (docker-compose, K8s sidecar all expose it), so no new port is added; auth is **default-deny opt-in** like the write API (D-016); the endpoint is **stateless** (no `Mcp-Session-Id`, no SSE streams) so D-002/D-014 hold. A new decision D-019 will record this deliberate derogation.

## Scope

### In

1. **`McpHttpController`** — `POST /mcp` only:
   - `Accept: application/json, text/event-stream` accepted; responses returned as plain JSON (`Content-Type: application/json`) for single request/response — no SSE stream, no session header.
   - Body = JSON-RPC request or batch → response(s) built by a **new shared core** extracted from `McpServer` (see refactoring below).
   - Unsupported methods keep the current `-32601` behaviour; `GET /mcp` (SSE stream) → `405` + `Allow: POST, DELETE` (documented as “streams not supported, stateless by design”).
2. **Protocol upgrade to `2025-06-18`** in the shared core (both transports):
   - `initialize` negotiates: if client asks for a version we do not implement, reply with our version (per spec, client decides).
   - Tool annotations: `search`, `repos`, `read_file`, `search_repos`, `health` → `readOnlyHint: true`; `add_repo`/`remove_repo` → `destructiveHint: true`.
   - Structured tool output: `outputSchema` on read-only tools + `structuredContent` in results.
   - `notifications/initialized` etc. keep no-op semantics.
   - Deprecate JSON-RPC **batching** on the HTTP transport (spec removed it in 2025-06-18): batch → `-32600`. stdio transport keeps batches (back-compat).
3. **Auth — default deny, opt-in** (`config/mcp-http.php` + gitignored `.local` variant, mirroring `ApiKeyPool`/webhooks conventions):
   - No config file and no `MCP_HTTP_KEYS` env → `403` on every `/mcp` call (405 stays for the method, but 403 wins for POST).
   - `X-API-Key` header matched against configured keys (same `ApiKeyPool` service, dedicated key pool or reuse with a `mcp-http` scope flag — implementation choice, documented).
   - Keys never logged (mask like `app:doctor`).
4. **OpenAPI 3.1 spec**: add `/mcp` path (403/405/200 responses, `apiKey` scheme reuse), bump `info.version`.
5. **Docs** (English, VitePress): new `docs/guide/mcp-http.md` (client config snippets for popular agents, curl examples, statelessness notes, “why no SSE/stream”), update `docs/guide/mcp.md` (cross-link + protocol version + annotations table), decision **D-019** in `docs/decisions.md`.
6. **CHANGELOG.md** entry under `## [Unreleased]` (French, per existing format) + `AppVersion`/`config/openapi.php` version sync per D-017.

### Out (tracked elsewhere)

- SSE streaming, resumable streams, sessions (`Mcp-Session-Id`) — rejected by design (stateless).
- OAuth 2.1 authorization for MCP remote servers — separate issue (OIDC epic).
- Rate-limit rule for `/mcp` — user can already declare one in `config/rate-limits.php` (`paths` restriction); no code change.

## Refactoring (must not regress stdio)

- Extract pure JSON-RPC logic from `McpServer` into a transport-agnostic core (e.g. `McpCore` or keep `McpServer` and add an `HttpBridge` facade): dispatch, initialize handshake, tool registry, error codes. `McpCommand`/`McpServer` stdio behaviour must stay byte-identical except the documented protocol-version/annotations changes.

## Acceptance criteria

- [ ] `POST /mcp` with `initialize` → result with `protocolVersion: "2025-06-18"`, `serverInfo`, `capabilities.tools`.
- [ ] `tools/list` returns 7 tools with annotations + `outputSchema` where applicable.
- [ ] `tools/call` `search` works end-to-end; Zoekt down → `isError: true` (same as stdio).
- [ ] Unconfigured server → `403`; wrong key → `401`; valid key → works. Key never appears in logs.
- [ ] `GET /mcp` → `405` + `Allow` header. Batch on HTTP → `-32600`. Batch on stdio still works.
- [ ] `/status.json` reports MCP HTTP transport enabled/disabled (opt-in visibility, like webhooks/API keys).
- [ ] Existing stdio tests green unchanged (modulo documented protocol changes).

## Tests

**Unit** (`tests/Unit/Service/`): core dispatch on new protocol version; annotations present; batch rejected on HTTP path, accepted on stdio; auth pool default-deny matrix (403/401/200); `initialize` version negotiation.

**Functional** (`KernelTestCase`, no external service — D-006):
- `McpHttpTest`: full handshake + `tools/list` + `tools/call` via the Symfony test client; 403/405 paths; `when@test` isolation (config file override like other opt-in features).
- Extend `McpCommandTest`: new protocol version + annotations in `tools/list` output; Zoekt-down tolerance kept.

Deterministic with Zoekt **up and down** (D-006/D-016/D-017). CI uses existing local git fixtures only — no network.

## Open-source repo smoke test (CI, optional job)

Reuse the `makeGitFixture` pattern but with a **real open-source repository** cloned at CI time (e.g. `--depth 1` of a small repo like `octocat/Hello-World`) to prove `app:build` + `/api/search` on real code. Marked `continue-on-error` initially, or gated behind a `ci-extras` workflow triggered on `workflow_dispatch`/schedule to keep PR CI fast and offline. (Same fixture strategy serves issues 002/003/005 — one shared workflow change.)