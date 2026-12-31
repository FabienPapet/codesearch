# MCP over HTTP

Since v0.8.0, CodeSearch also exposes its MCP server over HTTP (`POST /mcp`), for clients that cannot spawn a local process: web-based agents, shared team servers, CI bots. It is the same `McpServer` core as the stdio transport (same 7 tools, same behaviour), wrapped in a **stateless** HTTP endpoint.

The stdio transport (`app:mcp`) remains the default for desktop clients; the HTTP transport is **opt-in** and stays disabled until you declare at least one key.

## Enable it

Declare keys in `config/mcp-http.php` (versionable template, empty by default) or via environment:

```php
// config/mcp-http.local.php (gitignored, real keys)
return ['mcp_a7d9f2c4e1', 'mcp_k2f1b9d8e3'];
```

```bash
export MCP_HTTP_KEYS=mcp_a7d9f2c4e1,mcp_k2f1b9d8e3
# or a single key:
export MCP_HTTP_KEY=mcp_a7d9f2c4e1
```

**Default deny** (same philosophy as the [write API](/guide/api-keys) and [webhooks](/guide/webhooks)):

| Situation | Answer |
|---|---|
| No key configured | `403` — transport disabled |
| Missing `X-API-Key` header | `401` |
| Invalid key | `401` (the key is never logged, only masked) |
| Valid key | request processed |

Keys live in their own namespace: a write-API key (`config/api-keys.php`) does **not** open the MCP transport, and vice versa.

## Use it

One JSON-RPC 2.0 request per HTTP request, one JSON response per request:

```bash
curl -s -X POST http://localhost:8080/mcp \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: mcp_a7d9f2c4e1' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

Handshake, then a search:

```bash
curl -s -X POST http://localhost:8080/mcp \
  -H 'X-API-Key: mcp_…' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"my-agent","version":"0"}}}'

curl -s -X POST http://localhost:8080/mcp \
  -H 'X-API-Key: mcp_…' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"search","arguments":{"query":"repo:zoekt Webserver"}}}'
```

Client configuration (remote MCP servers section of most agents):

```json
{
  "mcpServers": {
    "codesearch": {
      "url": "http://codesearch.internal:8080/mcp",
      "headers": { "X-API-Key": "mcp_…" }
    }
  }
}
```

## Stateless subset

The endpoint implements the part of the Streamable HTTP transport that fits a stateless app (decision D-019):

- **No SSE stream**: `GET /mcp` answers `405` with an `Allow: POST, DELETE` header. There is no persistent server→client channel; every response is a plain `application/json` body.
- **No session**: no `Mcp-Session-Id` header is issued or required; `DELETE /mcp` answers `405` (nothing to close). Each request boots fresh service state from the config files, exactly like the stdio server.
- **No batching**: batch requests (JSON-RPC arrays) are rejected with error `-32600` — the 2025-06-18 spec removed them. The stdio transport keeps accepting batches (back-compat).
- **Protocol version `2025-06-18`**: tools carry `annotations` (`readOnlyHint` on `search`, `repos`, `read_file`, `search_repos`, `health`; `destructiveHint` on `add_repo`, `remove_repo`) so clients can ask for confirmation before destructive calls.
- **Notifications** (no `id` field) are accepted with `202` and no body.
- Protocol-level errors (parse error, invalid request, unknown method) travel inside HTTP `200` responses, per JSON-RPC convention — the transport never masks a protocol error as an HTTP error.

## Operational visibility

`GET /status.json` reports whether the transport is enabled:

```json
"mcp_http": { "configured": true }
```

The HTML status page shows the same ("Transport MCP HTTP : activé / désactivé"). A rate-limit rule can target the endpoint with a `paths` restriction in `config/rate-limits.php` (see [Rate Limiting](/guide/rate-limiting)).

## See also

- [MCP Server](/guide/mcp) — the stdio transport and the tool reference
- [API Keys](/guide/api-keys) — the write-API key pattern this transport mirrors
- [Decision D-019](/decisions) — why a stateless HTTP transport, and what was deliberately left out