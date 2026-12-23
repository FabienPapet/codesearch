# Saved Searches

Saved searches are named, versionnable search queries: declare them once in a
PHP config file and they become one-click links (`/saved/{name}`) and a JSON
API (`/api/saved`).

Like everything in CodeSearch, this is **stateless**: there is no database and
no server-side user state — the queries live in files you can version, review
and deploy like code.

## Configuration

Two files are merged (the local one last):

| File | Purpose | Versioned? |
|---|---|---|
| `config/saved-searches.php` | Team-wide queries (source of truth) | yes |
| `config/saved-searches.local.php` | Personal queries (gitignored) | no |

Structure (see `config/saved-searches.php.example` for five ready-made
examples):

```php
<?php

return [
    ['name' => 'go-funcs', 'query' => 'lang:Go regex:func \\w+\\(', 'description' => 'Go function declarations'],
    ['name' => 'todo-fixme', 'query' => 'TODO|FIXME|HACK|XXX', 'description' => 'Development debt'],
];
```

- `name` — short identifier, no spaces; used in `/saved/{name}` (case-insensitive).
- `query` — any [Zoekt query](./query-syntax).
- `description` — shown on the listing page.

Malformed entries (missing `name`/`query`) are skipped silently, so a typo in
one entry never takes the page down.

## Routes

| Route | Description |
|---|---|
| `GET /saved` | HTML page listing every saved query (with launch/preview links) |
| `GET /saved/{name}` | `302` redirect to `/search?q=<query>`; `404` when unknown |
| `GET /api/saved` | JSON envelope `{ok: true, searches: [{name, query, description}, …]}` |

The listing page is reachable from the top navigation (*Requêtes*).

## Examples worth saving

```php
return [
    // Regex on function declarations
    ['name' => 'go-funcs', 'query' => 'lang:Go regex:func \\w+\\(', 'description' => 'Go funcs'],
    // Technical debt markers
    ['name' => 'todo-fixme', 'query' => 'TODO|FIXME|HACK|XXX', 'description' => 'Debt'],
    // Symbol search (requires universal-ctags)
    ['name' => 'sym-main', 'query' => 'sym:main', 'description' => 'main() symbols'],
    // Restrict to one repository
    ['name' => 'repo-zoekt', 'query' => 'repo:zoekt', 'description' => 'zoekt only'],
    // Language filter
    ['name' => 'lang-python', 'query' => 'lang:Python', 'description' => 'Python code'],
];
```

## Why files and not a database?

Because the whole app is designed to be disposable: `data/` is a rebuildable
build artifact and `make rebuild` reconstructs the index from `config/repos.php`
alone. Saved searches follow the same rule — the config files **are** the state,
they ship with the repo (or a mounted secret in Kubernetes), and nothing needs
migrating when you redeploy.
