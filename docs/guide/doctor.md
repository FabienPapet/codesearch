# Doctor (`app:doctor`)

`app:doctor` runs a full installation diagnostic and prints a single report. It
writes nothing (no state, no cache) and exits with `0` when everything checked
is OK, `1` otherwise — handy as a readiness probe or a pre-deploy check.

```bash
php bin/console app:doctor
php bin/console app:doctor --skip-network   # local checks only
php bin/console app:doctor --timeout=20     # network timeout (default: 10s)
```

## What it checks

| Section | Check | Skipped with `--skip-network`? |
|---|---|---|
| (a) Binaries | `zoekt-webserver` and `zoekt-git-index` resolvable (env override → `~/go/bin` → `PATH`) | no |
| (b) Sidecar | `GET /healthz` and `/readyz` on `ZOEKT_ADDR` | no (localhost probe) |
| (c) Tokens | each pool token pings the provider API (GitHub `/user`, GitLab `/api/v4/user`) → `ok` / `401` / `403` / `rate-limited` | yes |
| (d) Repositories | each configured repo is reachable via `git ls-remote --exit-code <url> HEAD` (+ short remote commit) | yes |
| (e) `data/` | directory exists and is writable | no |

Security: tokens are **never** printed — only their last four characters
(`…abcd`), behind the same masking discipline as the rest of the app.

## Sample output

```text
(a) Binaires Zoekt
  ✓ zoekt-webserver — /Users/me/go/bin/zoekt-webserver
  ✓ zoekt-git-index — /Users/me/go/bin/zoekt-git-index

(b) Sidecar Zoekt (http://127.0.0.1:6070)
  ✓ healthz — ok
  ✓ readyz — ok

(c) Tokens d'API
  – github : aucun token configuré (accès anonyme)

(d) Dépôts configurés (git ls-remote, timeout 10s)
  ✓ demo — file:///Users/me/cs-fixtures/demo @ 1f2e3d4c5b6a

(e) Writabilité de data/
  ✓ data/ — /app/data ( writable)
```

## Options

| Option | Default | Description |
|---|---|---|
| `--skip-network` | off | Only run the local checks (a), (b), (e) |
| `--timeout=N` | `10` | Timeout (seconds) for token pings and `git ls-remote` |

## Exit codes

- `0` — every performed check passed.
- `1` — at least one check failed (the report lists them with `✗`).

Because the command is side-effect free, you can safely wire it into CI, a
Kubernetes `postStart` hook, or a cron alert: a non-zero exit means "fix
something before serving traffic".
