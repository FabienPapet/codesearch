# MCP Server

CodeSearch ships a built-in [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server, so any MCP client (Claude Desktop, Claude Code, OpenCode, …) can search your indexed code bases as a first-class tool — no HTTP service to run, no extra process: the server speaks **stdio** and is spawned by the client on demand.

## Run it

```bash
php bin/console app:mcp
```

The command reads JSON-RPC 2.0 messages on **stdin** and writes one JSON object per line on **stdout**. Debug logs go to **stderr** only, so the stdout channel stays a clean protocol stream. It boots the Symfony kernel, reuses the same services as the web app (`ZoektClient`, `RepoManager`, `Indexer`, `TokenPool`) and exits when stdin closes.

## Tools

| Tool | Input | Output |
|---|---|---|
| `search` | `query` (string, required), `num` (int), `context` (int) | Zoekt matches: files, line numbers, fragments |
| `repos` | — | Indexed repositories (name, url, provider, indexed flag) |
| `read_file` | `repo` (string), `path` (string) | Raw content of an indexed file |
| `search_repos` | `query` (string), `provider` (`github`\|`gitlab`) | Public repository search results |
| `add_repo` | `url` (string) | Adds a repo to the local config and indexes it |
| `remove_repo` | `name` (string) | Removes a repo from the local config |
| `health` | — | Zoekt health/ready state + repo counts |

Tool results are MCP content blocks: `{ "content": [{ "type": "text", "text": "<JSON>" }] }`. On failure the result carries `isError: true` with a structured message — the server never crashes the client session (e.g. when Zoekt is down, `search` returns a structured error, not a transport failure).

## Client configuration

Claude Desktop (`claude_desktop_config.json`) — or any client supporting the stdio transport:

```json
{
  "mcpServers": {
    "codesearch": {
      "command": "php",
      "args": ["/path/to/code-search/bin/console", "app:mcp"],
      "cwd": "/path/to/code-search"
    }
  }
}
```

For a Docker-based install, point the client at the container:

```json
{
  "mcpServers": {
    "codesearch": {
      "command": "docker",
      "args": ["run", "-i", "--rm",
               "-v", "codesearch-data:/app/data",
               "ghcr.io/fabienpapet/codesearch:latest",
               "app:mcp"]
    }
  }
}
```

## Protocol notes

- Protocol version: `2025-06-18`; server info: `codesearch` / current app version.
- Supported methods: `initialize`, `notifications/initialized` (no-op), `tools/list`, `tools/call`, `ping`. Unknown methods return JSON-RPC error `-32601`.
- Notifications (no `id`) get **no response**, per spec.
- Tools carry `annotations` (`readOnlyHint` / `destructiveHint`) since v0.8.0.
- Statelessness is preserved: the server keeps no session state between messages; each `tools/call` boots fresh service state from the config files (see [Configuration](/guide/configuration)).
- A remote, HTTP variant of this server exists: [MCP over HTTP](/guide/mcp-http) (opt-in, `X-API-Key`, default deny).

## See also

- [MCP over HTTP](/guide/mcp-http) — the same server on `POST /mcp` for clients that cannot spawn a process
- [API](/guide/api) — the equivalent HTTP endpoints (`/api/search`, `/api/repos`, …)
- [Query Syntax](/guide/query-syntax) — Zoekt query operators accepted by the `search` tool
- [Decision D-013](/decisions) — why an in-process stdio server instead of a separate HTTP transport
