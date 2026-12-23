# Configuration

CodeSearch is configured through environment variables and PHP config files.
The app is **stateless**: config files are the source of truth, and `data/` is a
disposable build artifact.

## Environment variables

| Variable | Role | Default |
|---|---|---|
| `APP_ENV` | Symfony environment | `prod` (in the image), `dev` locally |
| `APP_HOST` / `APP_PORT` | Web server bind address / port | `127.0.0.1` / `8080` |
| `ZOEKT_ADDR` | Address of the zoekt-webserver sidecar | `127.0.0.1:6070` |
| `ZOEKT_SPAWN` | `1`: `app:serve` spawns zoekt as a child process; `0`: external sidecar (K8s) | `1` |
| `ZOEKT_INDEX_BIN` / `ZOEKT_WEBSERVER_BIN` | Zoekt binaries when not on `PATH` | `~/go/bin`, then `PATH` |
| `GITHUB_TOKEN` / `GITLAB_TOKEN` | Single API key for private repos | — |
| `GITHUB_TOKENS` / `GITLAB_TOKENS` | **Multiple** keys (CSV): round-robin pool, auto-failover on 403/429 | — |
| `<PROVIDER>_TOKENS` / `<PROVIDER>_TOKEN` | Same pool mechanism for any provider type (e.g. `GITEA_TOKENS`) | — |
| `GITLAB_URL` | Self-hosted GitLab instance base URL | `https://gitlab.com` |
| `AUTOBUILD` | `1`: auto-build the index at startup when empty | `1` |

Copy `.env.example` to `.env.local` (or fill `.env`) — never commit real secrets.

## Repositories: `config/repos.php`

The source of truth for indexed repositories is **`config/repos.php`** (a versioned
PHP file). Each entry:

```php
return [
    [
        'url'       => 'https://github.com/owner/repo', // required (https/git/ssh/file URL)
        'name'      => 'my-alias',                      // optional (slug derived by default)
        'token_env' => 'GITHUB_TOKEN',                  // optional: env var holding the token for THIS repo
        'branch'    => 'develop',                       // optional: branch to index
    ],
];
```

- Repos added through the web UI land in `config/repos.local.php` (**gitignored**),
  which is merged with `config/repos.php` at boot.
- In Kubernetes, the source of truth is the `codesearch-repos` ConfigMap
  (`deploy/k8s/configmap-repos.yaml`).

### Per-repo token (`token_env`)

`token_env` pins a specific environment variable as the token for that repository
only — it takes priority over the pool. Use it when a repo lives on a custom
self-hosted instance with its own key:

```php
['url' => 'https://git.example.com/group/repo', 'token_env' => 'EXAMPLE_TOKEN'],
```

## Token pool: `config/tokens.php` (v0.2.0)

The `TokenPool` service keeps **one pool of API keys per provider type**, indexed
by provider. Keys come from two sources, which are **merged** (file first, then
env, de-duplicated):

### 1. File: `config/tokens.php`

Structure: `[ provider => [key1, key2, ...], ... ]`. The provider name must match
the provider detected by `RepoManager` (`github`, `gitlab`, `generic`) or a custom
provider type:

```php
<?php
// config/tokens.php — gitignored; replace in deployment with a mounted secret.
return [
    'github' => [
        'ghp_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        'ghp_yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy',
    ],
    'gitlab' => [
        'glpat-xxxxxxxxxxxxxxxxxxxx',
    ],
    // Custom self-hosted provider (e.g. Gitea): env var is GITEA_TOKENS / GITEA_TOKEN
    'gitea' => ['tea_xxx'],
];
```

See `config/tokens.php.example` for the commented template.

### 2. Environment variables (CSV)

The variable name is derived from the provider type:

```bash
GITHUB_TOKENS=ghp_aaa,ghp_bbb,ghp_ccc
GITLAB_TOKENS=glpat_aaa,glpat_bbb
GITEA_TOKENS=tea_aaa            # custom provider example
GITHUB_TOKEN=ghp_single          # single-key form, still supported (back-compat)
```

### Merge order & behavior

1. **File first**: keys from `config/tokens.php[provider]`, in order.
2. **Env second**: `<PROVIDER>_TOKENS` (CSV list), then `<PROVIDER>_TOKEN` (single),
   appended after the file keys.
3. Keys are trimmed, blank entries dropped, duplicates removed — the result is
   cached per instance.

### Round-robin & failover

- `TokenPool::get(provider)` returns the current key, advancing a per-provider
  cursor on each call (round-robin).
- On an authentication failure or rate limit (**403/429**), the client calls
  `TokenPool::markFailed(provider)`, which increments the cursor — the next request
  automatically uses the **next key** in the pool. With a single key, nothing rotates.
- No key is ever logged: clone URLs with embedded tokens are used in memory only
  and never persisted.

## GitLab self-hosted (`GITLAB_URL`)

Point `GITLAB_URL` at your instance (e.g. `https://git.example.com`); the browse
API and GitLab sync use `<GITLAB_URL>/api/v4/...`. Tokens work as usual through
`GITLAB_TOKEN` / `GITLAB_TOKENS` / `config/tokens.php`.
